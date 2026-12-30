import Foundation

struct Card: Codable, Identifiable, Hashable {
    var kind: String
    var id: Int
    var url: String
    var title: String
    var brand: String
    var retailer: String
    var imageUrl: String
    var price: Double?
    var compareAtPrice: Double?
    var currency: String
    var onSale: Bool
    var explore: Bool
    var reason: String
    var priceDrop: String
    var otherColours: [OtherColour]

    var label: String {
        if !retailer.isEmpty && !brand.isEmpty && retailer.localizedCaseInsensitiveContains(brand) == false && brand.localizedCaseInsensitiveContains(retailer) == false {
            return "\(brand) at \(retailer)"
        }
        return brand.isEmpty ? (retailer.isEmpty ? "Shop" : retailer) : brand
    }

    enum CodingKeys: String, CodingKey {
        case kind, id, url, title, brand, retailer, price, currency, reason
        case imageUrl = "image_url"
        case compareAtPrice = "compare_at_price"
        case onSale = "on_sale"
        case explore
        case priceDrop = "price_drop"
        case otherColours = "other_colours"
    }
}

struct OtherColour: Codable, Hashable {
    var name: String
    var url: String
}

struct ScoutStatus: Codable {
    var running: Bool
    var new: Int
    var drops: Int
    var tweaks: Int
    var reviewing: Bool?
}

struct ProfileState: Codable {
    var summary: String
    var fields: [String: String]
    var labels: [String: String]?
}

struct Tweak: Codable, Identifiable {
    var id: Int
    var kind: String
    var title: String
    var why: String
}

struct Bootstrap: Codable {
    var savedAt: String
    var claude: Bool
    var status: ScoutStatus
    var suggestions: [Card]
    var sales: [Card]
    var shortlist: [Card]
    var profile: ProfileState
    var tweaks: [Tweak]

    enum CodingKeys: String, CodingKey {
        case claude, status, suggestions, sales, shortlist, profile, tweaks
        case savedAt = "saved_at"
    }
}

struct QueuedAction: Codable, Identifiable {
    var id: String
    var type: String
    var suggestionId: Int?
    var productId: Int?
    var decision: String?
    var reason: String?
    var note: String?
    var wide: Bool?
    var tweakId: Int?
    var apply: Bool?

    enum CodingKeys: String, CodingKey {
        case id, type, decision, reason, note, wide, apply
        case suggestionId = "suggestion_id"
        case productId = "product_id"
        case tweakId = "tweak_id"
    }
}

struct ActionReply: Codable {
    var results: [ActionResult]
    var state: Bootstrap
}

struct ActionResult: Codable {
    var id: String
    var ok: Bool
    var message: String
}

struct LoginReply: Codable {
    var token: String
}
