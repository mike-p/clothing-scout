import SwiftUI

struct RootView: View {
    @EnvironmentObject private var store: ScoutStore

    var body: some View {
        if store.token == nil {
            LoginView()
        } else {
            TabView {
                CardList(title: "Suggestions", cards: store.state?.suggestions ?? [], mode: .decide)
                    .tabItem { Label("Suggestions", systemImage: "sparkles") }
                    .badge(store.state?.status.new ?? 0)
                CardList(title: "Sales", cards: store.state?.sales ?? [], mode: .decide)
                    .tabItem { Label("Sales", systemImage: "tag") }
                CardList(title: "Shortlist", cards: store.state?.shortlist ?? [], mode: .shortlist)
                    .tabItem { Label("Shortlist", systemImage: "bookmark") }
                    .badge(store.state?.status.drops ?? 0)
                FeedbackView()
                    .tabItem { Label("Feedback", systemImage: "text.bubble") }
                    .badge(store.state?.status.tweaks ?? 0)
                ProfileView()
                    .tabItem { Label("Profile", systemImage: "person") }
            }
        }
    }
}

struct LoginView: View {
    @EnvironmentObject private var store: ScoutStore
    @State private var password = ""

    var body: some View {
        VStack(alignment: .leading, spacing: 16) {
            Text("Clothing scout").font(.largeTitle.bold())
            Text("The same scout as the website, on your phone.")
                .foregroundStyle(.secondary)
            SecureField("Password", text: $password)
                .textFieldStyle(.roundedBorder)
                .textContentType(.password)
            Button("Sign in") { Task { await store.signIn(password: password) } }
                .buttonStyle(.borderedProminent)
                .disabled(password.isEmpty || store.busy)
            if !store.message.isEmpty { Text(store.message).foregroundStyle(.secondary) }
        }
        .padding(24)
    }
}

enum CardMode { case decide, shortlist }

struct CardList: View {
    @EnvironmentObject private var store: ScoutStore
    let title: String
    let cards: [Card]
    let mode: CardMode
    @State private var wide = true

    var body: some View {
        NavigationStack {
            List {
                if store.offline || !store.queue.isEmpty {
                    Text(store.offline ? "Offline. Changes are saved on this phone." : "Sending \(store.queue.count) saved change\(store.queue.count == 1 ? "" : "s")…")
                        .foregroundStyle(.secondary)
                }
                if title == "Suggestions" {
                    if store.state?.status.running == true {
                        Text("Searching the shops…").foregroundStyle(.secondary)
                    } else {
                        Toggle("Search the wider web", isOn: $wide)
                        Button("Get suggestions") { store.generate(wide: wide) }
                    }
                }
                if cards.isEmpty {
                    Text(emptyText).foregroundStyle(.secondary)
                }
                ForEach(cards) { card in
                    ItemCard(card: card, mode: mode)
                }
            }
            .navigationTitle(title)
            .refreshable {
                await store.refresh()
                await store.flush()
            }
        }
    }

    private var emptyText: String {
        if store.state == nil { return "Nothing saved on this phone yet." }
        return title == "Shortlist" ? "Nothing saved yet." : "Nothing here yet."
    }
}

struct ItemCard: View {
    @EnvironmentObject private var store: ScoutStore
    let card: Card
    let mode: CardMode
    @State private var reason = ""
    @State private var asking = false

    var body: some View {
        VStack(alignment: .leading, spacing: 8) {
            if let url = URL(string: card.imageUrl), !card.imageUrl.isEmpty {
                AsyncImage(url: url) { image in
                    image.resizable().scaledToFill()
                } placeholder: {
                    Color(.secondarySystemBackground)
                }
                .frame(maxWidth: .infinity)
                .frame(height: 220)
                .clipped()
            }
            Text(card.label).font(.caption).foregroundStyle(.secondary)
            Text(card.title).font(.headline)
            Text(price).font(.subheadline.bold())
            if card.onSale, let was = card.compareAtPrice, let now = card.price, was > now {
                Text("Was \(was.formatted(.currency(code: currency)))")
                    .font(.caption)
                    .foregroundStyle(.secondary)
            }
            if !card.priceDrop.isEmpty { Text(card.priceDrop).foregroundStyle(.secondary) }
            if !card.reason.isEmpty { Text(card.reason).font(.subheadline).foregroundStyle(.secondary) }
            if !card.otherColours.isEmpty {
                Text("Also in " + card.otherColours.map(\.name).joined(separator: ", "))
                    .font(.caption)
                    .foregroundStyle(.secondary)
            }
            if let url = URL(string: card.url), !card.url.isEmpty {
                Link("View in shop", destination: url)
            }
            if mode == .decide {
                HStack {
                    Button("Save to buy") { store.decide(card, decision: "yes") }
                    Button("Good pick") { store.decide(card, decision: "good") }
                    Button("Not for me") { asking = true }
                }
                .buttonStyle(.bordered)
                if asking {
                    TextField("Why not? (optional)", text: $reason)
                    Button("Send") {
                        store.decide(card, decision: "no", reason: reason)
                        asking = false
                        reason = ""
                    }
                }
            } else {
                Button("Remove") { store.unlike(card) }
            }
        }
        .padding(.vertical, 8)
    }

    private var currency: String { card.currency.isEmpty ? "GBP" : card.currency }

    private var price: String {
        guard let price = card.price else { return "Price unknown" }
        return price.formatted(.currency(code: currency))
    }
}

struct FeedbackView: View {
    @EnvironmentObject private var store: ScoutStore

    var body: some View {
        NavigationStack {
            List {
                if store.offline || !store.queue.isEmpty {
                    Text(store.offline ? "Offline. Changes are saved on this phone." : "Sending saved changes…")
                        .foregroundStyle(.secondary)
                }
                if store.state?.status.reviewing == true {
                    Text("Looking over your recent answers…").foregroundStyle(.secondary)
                }
                if let tweaks = store.state?.tweaks, !tweaks.isEmpty {
                    ForEach(tweaks) { tweak in
                        VStack(alignment: .leading, spacing: 8) {
                            Text(tweak.title).font(.headline)
                            Text(tweak.why).font(.subheadline).foregroundStyle(.secondary)
                            HStack {
                                Button(tweak.kind == "code" ? "Keep for later" : "Apply") { store.tweak(tweak, apply: true) }
                                Button("Dismiss") { store.tweak(tweak, apply: false) }
                            }
                            .buttonStyle(.bordered)
                        }
                        .padding(.vertical, 4)
                    }
                } else {
                    Text("No suggested tweaks right now.").foregroundStyle(.secondary)
                }
                if !store.message.isEmpty { Text(store.message).foregroundStyle(.secondary) }
            }
            .navigationTitle("Feedback")
            .refreshable { await store.refresh(); await store.flush() }
        }
    }
}

struct ProfileView: View {
    @EnvironmentObject private var store: ScoutStore
    @State private var note = ""

    var body: some View {
        NavigationStack {
            Form {
                if let profile = store.state?.profile {
                    if !profile.summary.isEmpty { Text(profile.summary) }
                    ForEach(profile.fields.keys.sorted(), id: \.self) { key in
                        if let value = profile.fields[key], !value.isEmpty {
                            LabeledContent(profile.labels?[key] ?? key.replacingOccurrences(of: "_", with: " "), value: value)
                        }
                    }
                }
                Section("Update") {
                    TextField("e.g. I need fewer shirts for now", text: $note, axis: .vertical)
                    Button("Save note") {
                        store.note(note)
                        note = ""
                    }
                    .disabled(note.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty)
                }
                if !store.message.isEmpty { Text(store.message).foregroundStyle(.secondary) }
                Button("Sign out", role: .destructive) { store.signOut() }
            }
            .navigationTitle("Profile")
        }
    }
}
