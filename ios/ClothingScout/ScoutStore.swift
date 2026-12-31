import Foundation
import LocalAuthentication
import Security
import SwiftUI

enum ScoutTab: String {
    case suggestions, sales, shortlist, feedback, profile
}

@MainActor
final class ScoutStore: ObservableObject {
    @Published var token: String?
    @Published var state: Bootstrap?
    @Published var queue: [QueuedAction] = []
    @Published var message = ""
    @Published var offline = false
    @Published var busy = false
    @Published var locked = false

    private let api = APIClient()
    private var flushing = false
    private var watching = false
    /// Goes up when the server confirms answers, so a copy requested before that is not shown.
    private var revision = 0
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
        queue = []
        saveCache()
    }

    func refresh() async {
        guard let token else { return }
        let started = revision
        do {
            let latest = try await api.bootstrap(token: token)
            guard self.token == token else { return }
            offline = false
            guard revision == started else { return }
            show(latest)
            saveCache()
        } catch APIError.signedOut {
            if self.token == token { sessionExpired() }
        } catch is DecodingError {
            message = "The scout sent a reply the app could not read."
        } catch {
            offline = true
            if state == nil { message = "No saved copy yet. Connect once to load your scout." }
        }
    }

    func decide(_ card: Card, decision: String, reason: String = "", fromSale: Bool = false) {
        var action = QueuedAction(id: UUID().uuidString, type: "decide", decision: decision, reason: reason)
        if fromSale || card.kind == "product" { action.productId = card.id } else { action.suggestionId = card.id }
        hide(card)
        enqueue(action)
    }

    func note(_ text: String) {
        enqueue(QueuedAction(id: UUID().uuidString, type: "note", note: text))
    }

    func unlike(_ card: Card) {
        state?.shortlist.removeAll { $0.id == card.id }
        enqueue(QueuedAction(id: UUID().uuidString, type: "unlike", suggestionId: card.id))
    }

    func generate(wide: Bool) {
        enqueue(QueuedAction(id: UUID().uuidString, type: "generate", wide: wide))
    }

    func tweak(_ tweak: Tweak, apply: Bool) {
        // A second tap while the first answer is still sending would ask the server twice.
        if queue.contains(where: { $0.type == "tweak" && $0.tweakId == tweak.id }) {
            return
        }
        state?.tweaks.removeAll { $0.id == tweak.id }
        enqueue(QueuedAction(id: UUID().uuidString, type: "tweak", tweakId: tweak.id, apply: apply))
    }

    func flush() async {
        guard token != nil, !queue.isEmpty, !flushing else { return }
        flushing = true
        await sendQueue()
        flushing = false
        startWatching()
    }

    /// Keeps going until answers given while an earlier one was sending have gone too.
    private func sendQueue() async {
        var tried = Set<String>()
        var failure: String?
        while let token {
            // The server takes 40 at a time. A failed change waits for the next flush.
            let sending = Array(queue.filter { !tried.contains($0.id) }.prefix(40))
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
                failure = failure ?? reply.results.first(where: { !$0.ok })?.message
                message = failure ?? reply.results.last?.message ?? "That change did not reach the scout."
                saveCache()
            } catch APIError.signedOut {
                if self.token == token { sessionExpired() }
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
            default:
                break
            }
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

    private func hide(_ card: Card) {
        state?.suggestions.removeAll { $0.kind == card.kind && $0.id == card.id }
        state?.sales.removeAll { $0.kind == card.kind && $0.id == card.id }
    }

    private func loadCache() {
        guard let data = try? Data(contentsOf: cacheURL),
              let saved = try? JSONDecoder().decode(Cache.self, from: data) else { return }
        state = saved.state
        queue = saved.queue
    }

    private func saveCache() {
        try? FileManager.default.createDirectory(at: cacheURL.deletingLastPathComponent(), withIntermediateDirectories: true)
        let data = try? JSONEncoder().encode(Cache(state: state, queue: queue))
        try? data?.write(to: cacheURL, options: .atomic)
    }
}

private struct Cache: Codable {
    var state: Bootstrap?
    var queue: [QueuedAction]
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
