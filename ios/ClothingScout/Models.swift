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
    var stockNote: String

    /// Ids can repeat between lists, so this includes which list it is from.
    var key: String { "\(kind)-\(id)" }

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
        case stockNote = "stock_note"
    }

    init(from decoder: Decoder) throws {
        let values = try decoder.container(keyedBy: CodingKeys.self)
        kind = try values.decode(String.self, forKey: .kind)
        id = try values.decode(Int.self, forKey: .id)
        url = try values.decode(String.self, forKey: .url)
        title = try values.decode(String.self, forKey: .title)
        brand = try values.decode(String.self, forKey: .brand)
        retailer = try values.decode(String.self, forKey: .retailer)
        imageUrl = try values.decode(String.self, forKey: .imageUrl)
        price = try values.decodeIfPresent(Double.self, forKey: .price)
        compareAtPrice = try values.decodeIfPresent(Double.self, forKey: .compareAtPrice)
        currency = try values.decode(String.self, forKey: .currency)
        onSale = try values.decode(Bool.self, forKey: .onSale)
        explore = try values.decode(Bool.self, forKey: .explore)
        reason = try values.decode(String.self, forKey: .reason)
        priceDrop = try values.decode(String.self, forKey: .priceDrop)
        otherColours = try values.decode([OtherColour].self, forKey: .otherColours)
        stockNote = try values.decodeIfPresent(String.self, forKey: .stockNote) ?? ""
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
    var errors: Int?
    var outcome: SearchOutcome?
}

struct SearchOutcome: Codable, Equatable {
    var id: String
    var ok: Bool
    var message: String
}

/// What the Shops, Profile and Feedback screens need beyond the main lists. Loaded when one of them opens.
struct Extras: Codable {
    var shops: [ShopGroup]
    var brands: [Brand]
    var scores: [ScoreChange]
    var notes: [SavedNote]
    var wardrobe: Wardrobe
    var kept: [Tweak]
    var report: [TextRow]
    var alertEmail: String
    var weekly: String
    var errors: [ErrorEntry]

    enum CodingKeys: String, CodingKey {
        case shops, brands, scores, notes, wardrobe, kept, report, weekly, errors
        case alertEmail = "alert_email"
    }
}

struct ShopGroup: Codable, Identifiable {
    var key: String
    var title: String
    var about: String
    var shops: [Shop]
    var id: String { key }
}

struct Shop: Codable, Hashable {
    var name: String
    var url: String
    var facts: String
    var note: String
}

struct Brand: Codable, Hashable {
    var name: String
    var url: String
    var hidden: Bool
}

struct SavedNote: Codable, Identifiable {
    var id: Int
    var body: String
    var meaning: String
    var when: String
}

struct TextRow: Codable, Hashable {
    var title: String
    var text: String
}

struct Wardrobe: Codable {
    var summary: String
    var details: [TextRow]
    var items: [TextRow]
}

struct ErrorEntry: Codable, Hashable {
    var title: String
    var detail: String
    var trace: String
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
    var details: String?
}

struct ScoreChange: Codable, Hashable {
    var tag: String
    var change: Double
}

struct FeedbackItem: Codable, Identifiable {
    var id: Int
    var title: String
    var url: String
    var brand: String
    var price: Double?
    var currency: String
    var decision: String
    var decisionLabel: String
    var reason: String
    var interpretation: String
    var unclear: Bool
    var source: String
    var when: String
    var changes: [ScoreChange]
    var older: Bool?

    enum CodingKeys: String, CodingKey {
        case id, title, url, brand, price, currency, decision, reason, interpretation, unclear, source, when, changes, older
        case decisionLabel = "decision_label"
    }
}

struct Bootstrap: Codable {
    var savedAt: String
    var claude: Bool
    var status: ScoutStatus
    var suggestions: [Card]
    var sales: [Card]
    var salesSet: SalesSet?
    var shortlist: [Card]
    var profile: ProfileState
    var tweaks: [Tweak]
    var feedback: [FeedbackItem]?

    enum CodingKeys: String, CodingKey {
        case claude, status, suggestions, sales, shortlist, profile, tweaks, feedback
        case savedAt = "saved_at"
        case salesSet = "sales_set"
    }
}

/// How many sale items today's set started with, and how many match in all.
struct SalesSet: Codable, Equatable {
    var size: Int
    var total: Int
    var more: Int
    var pickedAt: Int

    enum CodingKeys: String, CodingKey {
        case size, total, more
        case pickedAt = "picked_at"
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
    var feedbackId: Int?
    var noteId: Int?
    var brand: String?
    var email: String?

    enum CodingKeys: String, CodingKey {
        case id, type, decision, reason, note, wide, apply, brand, email
        case feedbackId = "feedback_id"
        case noteId = "note_id"
        case suggestionId = "suggestion_id"
        case productId = "product_id"
        case tweakId = "tweak_id"
    }
}

struct SeenRequest: Encodable {
    var list: String
    var upTo: Int

    enum CodingKeys: String, CodingKey {
        case list
        case upTo = "up_to"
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

    enum CodingKeys: String, CodingKey {
        case id, ok, message
    }
}

struct LoginReply: Codable {
    var token: String
}
