import Foundation

enum APIError: Error {
    case offline
    case signedOut
    case message(String)
}

struct APIClient {
    var base = URL(string: "https://mike-p.co.uk/clothing-scout/")!

    func login(password: String) async throws -> String {
        let reply: LoginReply = try await send(route: "login", token: nil, body: ["password": password])
        return reply.token
    }

    func bootstrap(token: String) async throws -> Bootstrap {
        try await send(route: "bootstrap", token: token, body: nil)
    }

    func extras(token: String) async throws -> Extras {
        try await send(route: "extras", token: token, body: nil)
    }

    func sendActions(token: String, actions: [QueuedAction]) async throws -> ActionReply {
        try await send(route: "actions", token: token, encoded: try JSONEncoder().encode(["actions": actions]))
    }

    func markSeen(token: String, list: String, upTo: Int) async throws -> Bootstrap {
        try await send(route: "seen", token: token, encoded: try JSONEncoder().encode(SeenRequest(list: list, upTo: upTo)))
    }

    private func send<T: Decodable>(route: String, token: String?, body: [String: String]? = nil, encoded: Data? = nil) async throws -> T {
        var request = URLRequest(url: URL(string: "?api=\(route)", relativeTo: base)!)
        request.httpMethod = body == nil && encoded == nil ? "GET" : "POST"
        // Checking shops or rereading a reason can take over a minute.
        request.timeoutInterval = route == "actions" ? 180 : 60
        request.setValue("application/json", forHTTPHeaderField: "Accept")
        if let token {
            request.setValue("Bearer \(token)", forHTTPHeaderField: "Authorization")
            request.setValue(token, forHTTPHeaderField: "X-Scout-Token")
        }
        if let encoded {
            request.setValue("application/json", forHTTPHeaderField: "Content-Type")
            request.httpBody = encoded
        } else if let body {
            request.setValue("application/json", forHTTPHeaderField: "Content-Type")
            request.httpBody = try JSONEncoder().encode(body)
        }
        let data: Data
        let response: URLResponse
        do {
            (data, response) = try await URLSession.shared.data(for: request)
        } catch {
            throw APIError.offline
        }
        let status = (response as? HTTPURLResponse)?.statusCode ?? 0
        let serverMessage = (try? JSONDecoder().decode([String: String].self, from: data))?["error"]
        if status == 401 {
            if token == nil {
                throw APIError.message(serverMessage ?? "That password did not match.")
            }
            throw APIError.signedOut
        }
        if status >= 400 {
            throw APIError.message(serverMessage ?? "The scout could not be reached.")
        }
        return try JSONDecoder().decode(T.self, from: data)
    }
}
