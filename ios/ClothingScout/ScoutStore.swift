import Foundation
import Security
import SwiftUI

@MainActor
final class ScoutStore: ObservableObject {
    @Published var token: String?
    @Published var state: Bootstrap?
    @Published var queue: [QueuedAction] = []
    @Published var message = ""
    @Published var offline = false
    @Published var busy = false

    private let api = APIClient()
    private var flushing = false
    private let cacheURL = FileManager.default.urls(for: .applicationSupportDirectory, in: .userDomainMask)[0]
        .appendingPathComponent("clothing-scout.json")

    func start() async {
        URLCache.shared = URLCache(memoryCapacity: 32_000_000, diskCapacity: 200_000_000)
        loadCache()
        token = Keychain.read()
        guard token != nil else { return }
        await refresh()
        await flush()
        await watchSearch()
    }

    func signIn(password: String) async {
        busy = true
        defer { busy = false }
        do {
            let token = try await api.login(password: password)
            Keychain.save(token)
            self.token = token
            offline = false
            await refresh()
        } catch APIError.offline {
            message = "No connection. Try again when you are online."
        } catch APIError.message(let text) {
            message = text
        } catch {
            message = "The scout could not be reached."
        }
    }

    func signOut() {
        Keychain.delete()
        token = nil
        state = nil
        queue = []
        saveCache()
    }

    func refresh() async {
        guard let token else { return }
        do {
            state = try await api.bootstrap(token: token)
            offline = false
            saveCache()
        } catch APIError.signedOut {
            signOut()
        } catch is DecodingError {
            message = "The scout sent a reply the app could not read."
        } catch {
            offline = true
            if state == nil { message = "No saved copy yet. Connect once to load your scout." }
        }
    }

    func decide(_ card: Card, decision: String, reason: String = "") {
        var action = QueuedAction(id: UUID().uuidString, type: "decide", decision: decision, reason: reason)
        if card.kind == "product" { action.productId = card.id } else { action.suggestionId = card.id }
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
        state?.tweaks.removeAll { $0.id == tweak.id }
        enqueue(QueuedAction(id: UUID().uuidString, type: "tweak", tweakId: tweak.id, apply: apply))
    }

    func flush() async {
        guard let token, !queue.isEmpty, !flushing else { return }
        flushing = true
        defer { flushing = false }
        let sending = queue
        do {
            let reply = try await api.sendActions(token: token, actions: sending)
            let done = Set(reply.results.filter(\.ok).map(\.id))
            queue.removeAll { done.contains($0.id) }
            state = reply.state
            offline = false
            if let last = reply.results.last { message = last.message }
            saveCache()
            await watchSearch()
        } catch APIError.signedOut {
            signOut()
        } catch {
            offline = true
            message = "Saved on this phone. \(queue.count) change\(queue.count == 1 ? "" : "s") will be sent when you are back online."
            saveCache()
        }
    }

    func watchSearch() async {
        guard token != nil, state?.status.running == true else { return }
        for _ in 0..<90 {
            try? await Task.sleep(for: .seconds(2))
            await refresh()
            if state?.status.running != true { return }
        }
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

enum Keychain {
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
