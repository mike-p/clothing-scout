import Foundation
import LocalAuthentication
import Security
import SwiftUI

enum ScoutTab: String {
    case suggestions, sales, shortlist, shops, profile
}

@MainActor
final class ScoutStore: ObservableObject {
    @Published var token: String?
    @Published var state: Bootstrap?
    @Published var extras: Extras?
    @Published var extrasFailed = false
    @Published var queue: [QueuedAction] = []
    @Published var message = ""
    @Published var offline = false
    /// The server answered, but with an error. Not the same as having no connection.
    @Published var trouble = false
    @Published var busy = false
    @Published var locked = false

    /// Cards on their way out. They stay in their list until the animation ends.
    @Published private(set) var leaving: [String: Departure] = [:]

    private let api = APIClient()
    private var flushing = false
    private var watching = false
    /// Goes up when the server confirms answers, so a copy requested before that is not shown.
    private var revision = 0
    /// A server copy that arrived while a card was leaving, shown once it has gone so the list does not jump.
    private var held: Bootstrap?
    private let cacheURL = FileManager.default.urls(for: .applicationSupportDirectory, in: .userDomainMask)[0]
        .appendingPathComponent("clothing-scout.json")

    func start() async {
        URLCache.shared = URLCache(memoryCapacity: 32_000_000, diskCapacity: 200_000_000)
        loadCache()
        guard Keychain.exists() else { return }
        locked = true
        await unlock()
    }

    func unlock() async {
        busy = true
        defer { busy = false }
        do {
            try await FaceID.confirm()
            guard let saved = Keychain.read() else {
                locked = false
                return
            }
            token = saved
            locked = false
            message = ""
            await refresh()
            await flush()
            startWatching()
        } catch {
            locked = true
            message = "Face ID did not unlock the scout."
        }
    }

    func usePasswordInstead() {
        Keychain.delete()
        token = nil
        locked = false
        message = ""
    }

    func signIn(password: String) async {
        busy = true
        defer { busy = false }
        do {
            let token = try await api.login(password: password)
            Keychain.save(token)
            self.token = token
            offline = false
            message = ""
            await refresh()
            await flush()
            startWatching()
        } catch APIError.offline {
            message = "No connection. Try again when you are online."
        } catch APIError.message(let text) {
            message = text
        } catch APIError.signedOut {
            message = "That password did not match."
        } catch {
            message = "The scout could not be reached."
        }
    }

    func signOut() {
        Keychain.delete()
        token = nil
        locked = false
        state = nil
        extras = nil
        queue = []
        leaving = [:]
        held = nil
        saveCache()
    }

    func refresh() async {
        guard let token else { return }
        let started = revision
        do {
            let latest = try await api.bootstrap(token: token)
            guard self.token == token else { return }
            offline = false
            trouble = false
            guard revision == started else { return }
            show(latest)
            saveCache()
        } catch APIError.signedOut {
            if self.token == token { sessionExpired() }
        } catch is DecodingError {
            message = "The scout sent a reply the app could not read."
        } catch APIError.message {
            offline = false
            trouble = true
            if state == nil { message = "The scout had a problem. Try again in a moment." }
        } catch {
            offline = true
            if state == nil { message = "No saved copy yet. Connect once to load your scout." }
        }
    }

    func decide(_ card: Card, decision: String, reason: String = "", fromSale: Bool = false) {
        var action = QueuedAction(id: UUID().uuidString, type: "decide", decision: decision, reason: reason)
        if fromSale || card.kind == "product" { action.productId = card.id } else { action.suggestionId = card.id }
        leave(card, as: Departure(decision))
        enqueue(action)
    }

    private func leave(_ card: Card, as departure: Departure) {
        leaving[card.key] = departure
    }

    func slideAway(_ card: Card) { leaving[card.key]?.moving = true }

    /// Takes the card out of its list. Call inside withAnimation so the next one moves up into its place.
    func finishLeaving(_ card: Card) {
        guard leaving[card.key] != nil else { return }
        // Stays off screen while the gap closes, so it does not drift back in.
        leaving[card.key]?.gone = true
        if !cardsMoving, token != nil, let latest = held {
            held = nil
            show(latest)
            startWatching()
        }
        state?.remove([card.key])
        saveCache()
    }

    func forgetDeparture(_ card: Card) { leaving[card.key] = nil }

    private var cardsMoving: Bool { leaving.values.contains { !$0.gone } }

    func note(_ text: String) {
        enqueue(QueuedAction(id: UUID().uuidString, type: "note", note: text))
    }

    func unlike(_ card: Card) {
        leave(card, as: Departure("remove"))
        enqueue(QueuedAction(id: UUID().uuidString, type: "unlike", suggestionId: card.id))
    }

    /// Always looks beyond the shops I follow, as that is where new ones come from.
    func generate() {
        enqueue(QueuedAction(id: UUID().uuidString, type: "generate", wide: true))
    }

    func tweak(_ tweak: Tweak, apply: Bool) {
        // A second tap while the first answer is still sending would ask the server twice.
        if queue.contains(where: { $0.type == "tweak" && $0.tweakId == tweak.id }) {
            return
        }
        state?.tweaks.removeAll { $0.id == tweak.id }
        enqueue(QueuedAction(id: UUID().uuidString, type: "tweak", tweakId: tweak.id, apply: apply))
    }

    func undo(_ item: FeedbackItem) {
        state?.feedback?.removeAll { $0.id == item.id }
        enqueue(QueuedAction(id: UUID().uuidString, type: "undo_feedback", feedbackId: item.id))
    }

    func correct(_ item: FeedbackItem, decision: String, reason: String) {
        enqueue(QueuedAction(id: UUID().uuidString, type: "correct_feedback", decision: decision, reason: decision == "no" ? reason : "", feedbackId: item.id))
    }

    func deleteNote(_ note: SavedNote) {
        extras?.notes.removeAll { $0.id == note.id }
        enqueue(QueuedAction(id: UUID().uuidString, type: "delete_note", noteId: note.id))
    }

    func setBrand(_ brand: Brand, hidden: Bool) {
        if let index = extras?.brands.firstIndex(where: { $0.name == brand.name }) { extras?.brands[index].hidden = hidden }
        enqueue(QueuedAction(id: UUID().uuidString, type: hidden ? "never_brand" : "allow_brand", brand: brand.name))
    }

    func saveAlert(email: String) {
        enqueue(QueuedAction(id: UUID().uuidString, type: "save_alert", email: email))
    }

    /// Checks prices or shops, or reviews feedback. A second tap while one is waiting does nothing.
    func run(_ type: String) {
        guard !isWaiting(type) else { return }
        enqueue(QueuedAction(id: UUID().uuidString, type: type))
    }

    func isWaiting(_ type: String) -> Bool { queue.contains { $0.type == type } }

    /// True from the tap on Get suggestions until the server says the search is over.
    var searching: Bool { state?.status.running == true || (!offline && isWaiting("generate")) }

    func loadExtras() async {
        guard let token else { return }
        do {
            let latest = try await api.extras(token: token)
            guard self.token == token else { return }
            extras = latest
            extrasFailed = false
            saveCache()
        } catch APIError.signedOut {
            if self.token == token { sessionExpired() }
        } catch {
            // Leaving a screen cancels its request, which is not a failure.
            if !Task.isCancelled { extrasFailed = true }
        }
    }

    func markErrorsSeen() {
        guard let token, (state?.status.errors ?? 0) > 0 else { return }
        state?.status.errors = 0
        Task { _ = try? await api.markSeen(token: token, list: "errors", upTo: 0) }
    }

    func flush() async {
        guard token != nil, !queue.isEmpty, !flushing else { return }
        flushing = true
        await sendQueue()
        flushing = false
        startWatching()
    }

    private static let checks: Set<String> = ["check_prices", "check_shops", "review_feedback", "more_sales"]

    /// The card itself confirms these. A reason is different: the reply says what was learned from it.
    private static func shownOnCard(_ action: QueuedAction) -> Bool {
        action.type == "unlike" || (action.type == "decide" && (action.reason ?? "").isEmpty)
    }

    private static func isConnection(_ error: Error) -> Bool {
        if case APIError.offline = error { return true }
        return false
    }

    /// Keeps going until answers given while an earlier one was sending have gone too.
    private func sendQueue() async {
        var tried = Set<String>()
        var failure: String?
        while let token {
            // The server takes 40 at a time. A failed change waits for the next flush.
            // Slow checks go last and alone, so one that fails cannot hold up answers.
            let waiting = queue.filter { !tried.contains($0.id) }
            let answers = waiting.filter { !Self.checks.contains($0.type) }
            let sending = Array(answers.isEmpty ? waiting.prefix(1) : answers.prefix(40))
            if sending.isEmpty { return }
            tried.formUnion(sending.map(\.id))
            do {
                let reply = try await api.sendActions(token: token, actions: sending)
                guard self.token == token else { return }
                let done = Set(reply.results.filter(\.ok).map(\.id))
                queue.removeAll { done.contains($0.id) }
                revision += 1
                show(reply.state)
                offline = false
                trouble = false
                failure = failure ?? reply.results.first(where: { !$0.ok })?.message
                if let failure {
                    message = failure
                } else if !sending.allSatisfy(Self.shownOnCard) {
                    message = reply.results.last?.message ?? "That change did not reach the scout."
                }
                saveCache()
                if extras != nil, sending.contains(where: { !["decide", "unlike", "generate"].contains($0.type) }) {
                    await loadExtras()
                }
            } catch APIError.signedOut {
                if self.token == token { sessionExpired() }
                return
            } catch let error where !Self.isConnection(error) {
                offline = false
                if sending.allSatisfy({ Self.checks.contains($0.type) }) {
                    // Trying a check again is one tap, so it is not kept to fail again later.
                    queue.removeAll { tried.contains($0.id) && Self.checks.contains($0.type) }
                    failure = "The scout had a problem and could not finish that check. Try again later."
                    message = failure ?? ""
                    saveCache()
                    continue
                }
                trouble = true
                message = "The scout had a problem. Your changes are saved on this phone. Pull down to try again."
                saveCache()
                return
            } catch {
                offline = true
                message = "Saved on this phone. \(queue.count) change\(queue.count == 1 ? "" : "s") will be sent when you are back online."
                saveCache()
                return
            }
        }
    }

    /// Clears a tab's badge here and on the server. If it does not get through, the next refresh brings the badge back.
    func markSeen(_ tab: ScoutTab) {
        guard let token, let current = state else { return }
        var upTo = 0
        switch tab {
        case .suggestions:
            guard current.status.new > 0 else { return }
            upTo = current.suggestions.map(\.id).max() ?? 0
            state?.status.new = 0
        case .shortlist:
            guard current.status.drops > 0 else { return }
            state?.status.drops = 0
        default:
            return
        }
        let started = revision
        Task {
            guard let latest = try? await api.markSeen(token: token, list: tab.rawValue, upTo: upTo),
                  self.token == token, revision == started else { return }
            show(latest)
            saveCache()
        }
    }

    private func startWatching() {
        guard !watching, token != nil, state?.status.running == true else { return }
        watching = true
        Task {
            await watchSearch()
            watching = false
        }
    }

    private func watchSearch() async {
        for _ in 0..<90 {
            try? await Task.sleep(for: .seconds(2))
            guard token != nil else { return }
            await refresh()
            if state?.status.running != true { return }
        }
    }

    /// Shows a server copy without bringing back items whose answers are still waiting to send.
    private func show(_ latest: Bootstrap) {
        guard !cardsMoving else {
            held = latest
            return
        }
        var latest = latest
        for action in queue {
            switch action.type {
            case "decide":
                if let id = action.productId { latest.sales.removeAll { $0.id == id } }
                if let id = action.suggestionId { latest.suggestions.removeAll { $0.id == id } }
            case "unlike":
                latest.shortlist.removeAll { $0.id == action.suggestionId }
            case "tweak":
                latest.tweaks.removeAll { $0.id == action.tweakId }
            case "undo_feedback":
                latest.feedback?.removeAll { $0.id == action.feedbackId }
            default:
                break
            }
        }
        // Say how a search ended, but only one this phone was watching.
        if state?.status.running == true, !latest.status.running, let outcome = latest.status.outcome {
            message = outcome.message
        }
        state = latest
    }

    /// The server no longer accepts this sign-in. Unsent answers stay on the phone for the next one.
    private func sessionExpired() {
        Keychain.delete()
        token = nil
        locked = false
        message = queue.isEmpty
            ? "Your sign-in has expired. Sign in again."
            : "Your sign-in has expired. Sign in again to send \(queue.count) saved change\(queue.count == 1 ? "" : "s")."
        saveCache()
    }

    private func enqueue(_ action: QueuedAction) {
        queue.append(action)
        saveCache()
        Task { await flush() }
    }

    private func loadCache() {
        guard let data = try? Data(contentsOf: cacheURL),
              let saved = try? JSONDecoder().decode(Cache.self, from: data) else { return }
        state = saved.state
        extras = saved.extras
        queue = saved.queue
    }

    private func saveCache() {
        try? FileManager.default.createDirectory(at: cacheURL.deletingLastPathComponent(), withIntermediateDirectories: true)
        // Already answered, so a card still on its way out should not come back after a restart.
        var state = state
        state?.remove(Set(leaving.keys))
        let data = try? JSONEncoder().encode(Cache(state: state, queue: queue, extras: extras))
        try? data?.write(to: cacheURL, options: .atomic)
    }
}

/// How a card leaves its list: it confirms the answer, then slides off.
struct Departure {
    var text: String
    var symbol: String
    var colour: Color
    var toRight: Bool
    var moving = false
    var gone = false

    init(_ decision: String) {
        switch decision {
        case "yes": (text, symbol, colour, toRight) = ("Saved to Shortlist", "bookmark.fill", ScoutTheme.accent, true)
        case "good": (text, symbol, colour, toRight) = ("Good pick", "hand.thumbsup.fill", ScoutTheme.accent, true)
        case "no": (text, symbol, colour, toRight) = ("Not for me", "hand.thumbsdown.fill", ScoutTheme.sale, false)
        default: (text, symbol, colour, toRight) = ("Removed", "bookmark.slash.fill", ScoutTheme.sale, false)
        }
    }
}

private extension Bootstrap {
    mutating func remove(_ keys: Set<String>) {
        suggestions.removeAll { keys.contains($0.key) }
        sales.removeAll { keys.contains($0.key) }
        shortlist.removeAll { keys.contains($0.key) }
    }
}

private struct Cache: Codable {
    var state: Bootstrap?
    var queue: [QueuedAction]
    var extras: Extras?
}

enum FaceID {
    static func confirm() async throws {
        let context = LAContext()
        var error: NSError?
        guard context.canEvaluatePolicy(.deviceOwnerAuthentication, error: &error) else { return }
        let ok = try await context.evaluatePolicy(.deviceOwnerAuthentication, localizedReason: "Unlock Clothing Scout")
        if !ok { throw APIError.message("Face ID did not unlock the scout.") }
    }
}

enum Keychain {
    static func exists() -> Bool {
        let query: [String: Any] = [
            kSecClass as String: kSecClassGenericPassword,
            kSecAttrAccount as String: "scout-token",
            kSecReturnData as String: false,
        ]
        return SecItemCopyMatching(query as CFDictionary, nil) == errSecSuccess
    }

    static func save(_ token: String) {
        delete()
        let query: [String: Any] = [
            kSecClass as String: kSecClassGenericPassword,
            kSecAttrAccount as String: "scout-token",
            kSecValueData as String: Data(token.utf8),
        ]
        SecItemAdd(query as CFDictionary, nil)
    }

    static func read() -> String? {
        let query: [String: Any] = [
            kSecClass as String: kSecClassGenericPassword,
            kSecAttrAccount as String: "scout-token",
            kSecReturnData as String: true,
        ]
        var item: CFTypeRef?
        guard SecItemCopyMatching(query as CFDictionary, &item) == errSecSuccess, let data = item as? Data else { return nil }
        return String(data: data, encoding: .utf8)
    }

    static func delete() {
        let query: [String: Any] = [
            kSecClass as String: kSecClassGenericPassword,
            kSecAttrAccount as String: "scout-token",
        ]
        SecItemDelete(query as CFDictionary)
    }
}
