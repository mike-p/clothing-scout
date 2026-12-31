import SwiftUI

struct RootView: View {
    @EnvironmentObject private var store: ScoutStore
    @State private var tab = ScoutTab.suggestions

    var body: some View {
        Group {
            if store.locked {
                LockView()
            } else if store.token == nil {
                LoginView()
            } else {
                TabView(selection: $tab) {
                    CardList(title: "Suggestions", cards: store.state?.suggestions ?? [], mode: .decide)
                        .tabItem { Label("Suggestions", systemImage: "sparkles") }
                        .tag(ScoutTab.suggestions)
                        .badge(store.state?.status.new ?? 0)
                    CardList(title: "Sales", cards: store.state?.sales ?? [], mode: .decide)
                        .tabItem { Label("Sales", systemImage: "tag") }
                        .tag(ScoutTab.sales)
                    CardList(title: "Shortlist", cards: store.state?.shortlist ?? [], mode: .shortlist)
                        .tabItem { Label("Shortlist", systemImage: "bookmark") }
                        .tag(ScoutTab.shortlist)
                        .badge(store.state?.status.drops ?? 0)
                    FeedbackView()
                        .tabItem { Label("Feedback", systemImage: "text.bubble") }
                        .tag(ScoutTab.feedback)
                        .badge(store.state?.status.tweaks ?? 0)
                    ProfileView()
                        .tabItem { Label("Profile", systemImage: "person") }
                        .tag(ScoutTab.profile)
                }
                .onAppear { store.markSeen(tab) }
                .onChange(of: tab) { store.markSeen(tab) }
                .onChange(of: store.state?.status.new) { store.markSeen(tab) }
                .onChange(of: store.state?.status.drops) { store.markSeen(tab) }
                .toolbarBackground(ScoutTheme.card, for: .tabBar)
                .toolbarBackground(.visible, for: .tabBar)
                .toolbarColorScheme(.light, for: .tabBar)
            }
        }
        .background(ScoutTheme.bg.ignoresSafeArea())
        .preferredColorScheme(.light)
    }
}

struct LockView: View {
    @EnvironmentObject private var store: ScoutStore

    var body: some View {
        VStack(alignment: .leading, spacing: 16) {
            Text("Clothing scout").font(ScoutTheme.display(34)).foregroundStyle(ScoutTheme.ink)
            Text("Unlock with Face ID to open your saved scout.")
                .font(ScoutTheme.body())
                .foregroundStyle(ScoutTheme.muted)
            Button("Unlock with Face ID") { Task { await store.unlock() } }
                .buttonStyle(ScoutPrimaryButton())
                .disabled(store.busy)
            Button("Use password instead") { store.usePasswordInstead() }
                .font(ScoutTheme.label())
                .foregroundStyle(ScoutTheme.accent)
            if !store.message.isEmpty { Text(store.message).font(ScoutTheme.body(13)).foregroundStyle(ScoutTheme.muted) }
        }
        .padding(24)
        .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .topLeading)
        .background(ScoutTheme.bg)
    }
}

struct LoginView: View {
    @EnvironmentObject private var store: ScoutStore
    @State private var password = ""

    var body: some View {
        VStack(alignment: .leading, spacing: 16) {
            Text("Clothing scout").font(ScoutTheme.display(34)).foregroundStyle(ScoutTheme.ink)
            Text("The same scout as the website, on your phone.")
                .font(ScoutTheme.body())
                .foregroundStyle(ScoutTheme.muted)
            SecureField("Password", text: $password)
                .font(ScoutTheme.body())
                .padding(12)
                .background(ScoutTheme.card)
                .overlay(RoundedRectangle(cornerRadius: 10).stroke(ScoutTheme.line, lineWidth: 1))
                .textContentType(.password)
            Button("Sign in") { Task { await store.signIn(password: password) } }
                .buttonStyle(ScoutPrimaryButton())
                .disabled(password.isEmpty || store.busy)
            if !store.message.isEmpty { Text(store.message).font(ScoutTheme.body(13)).foregroundStyle(ScoutTheme.muted) }
        }
        .padding(24)
        .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .topLeading)
        .background(ScoutTheme.bg)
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
                Text(title)
                    .font(ScoutTheme.display(28))
                    .foregroundStyle(ScoutTheme.ink)
                    .listRowBackground(Color.clear)
                    .listRowSeparator(.hidden)
                    .listRowInsets(EdgeInsets(top: 8, leading: 16, bottom: 4, trailing: 16))
                if store.offline || !store.queue.isEmpty {
                    Text(store.offline ? "Offline. Changes are saved on this phone." : "Sending \(store.queue.count) saved change\(store.queue.count == 1 ? "" : "s")…")
                        .font(ScoutTheme.body(13))
                        .foregroundStyle(ScoutTheme.muted)
                        .listRowBackground(Color.clear)
                        .listRowSeparator(.hidden)
                }
                if title == "Suggestions" {
                    if store.state?.status.running == true {
                        Text("Searching the shops…").font(ScoutTheme.body()).foregroundStyle(ScoutTheme.muted)
                            .listRowBackground(Color.clear)
                            .listRowSeparator(.hidden)
                    } else {
                        Toggle("Search the wider web", isOn: $wide)
                            .font(ScoutTheme.body())
                            .foregroundStyle(ScoutTheme.ink)
                            .tint(ScoutTheme.accent)
                            .listRowBackground(ScoutTheme.card)
                        Button("Get suggestions") { store.generate(wide: wide) }
                            .buttonStyle(ScoutPrimaryButton())
                            .listRowBackground(Color.clear)
                            .listRowSeparator(.hidden)
                    }
                    Text("Swipe right to save · left to pass")
                        .font(ScoutTheme.body(13))
                        .foregroundStyle(ScoutTheme.muted)
                        .listRowBackground(Color.clear)
                        .listRowSeparator(.hidden)
                }
                if cards.isEmpty {
                    Text(emptyText).font(ScoutTheme.body()).foregroundStyle(ScoutTheme.muted)
                        .listRowBackground(Color.clear)
                        .listRowSeparator(.hidden)
                }
                ForEach(Array(cards.enumerated()), id: \.element.id) { index, card in
                    ItemCard(card: card, mode: mode, fromSale: title == "Sales", position: title == "Suggestions" ? "\(index + 1) of \(cards.count)" : nil)
                        .listRowBackground(Color.clear)
                        .listRowSeparator(.hidden)
                        .listRowInsets(EdgeInsets(top: 8, leading: 16, bottom: 8, trailing: 16))
                }
            }
            .scrollContentBackground(.hidden)
            .background(ScoutTheme.bg)
            .toolbar(.hidden, for: .navigationBar)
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
    @Environment(\.openURL) private var openURL
    let card: Card
    let mode: CardMode
    var fromSale = false
    var position: String?
    @State private var asking = false

    var body: some View {
        VStack(alignment: .leading, spacing: 12) {
            HStack {
                if card.onSale || !card.priceDrop.isEmpty {
                    Text(card.priceDrop.isEmpty ? "Sale" : "Price drop")
                        .font(ScoutTheme.label(12))
                        .foregroundStyle(.white)
                        .padding(.horizontal, 8)
                        .padding(.vertical, 4)
                        .background(ScoutTheme.sale)
                        .clipShape(Capsule())
                } else if card.explore {
                    Text("New idea")
                        .font(ScoutTheme.label(12))
                        .foregroundStyle(ScoutTheme.accent)
                        .padding(.horizontal, 8)
                        .padding(.vertical, 4)
                        .background(ScoutTheme.flash)
                        .clipShape(Capsule())
                }
                Spacer()
                if let position { Text(position).font(ScoutTheme.body(12)).foregroundStyle(ScoutTheme.muted) }
            }
            photo
            Text(card.label.uppercased())
                .font(ScoutTheme.label(12))
                .foregroundStyle(ScoutTheme.muted)
                .tracking(0.6)
                .fixedSize(horizontal: false, vertical: true)
            if !card.otherColours.isEmpty {
                Text("+\(card.otherColours.count) sale colours")
                    .font(ScoutTheme.body(13))
                    .foregroundStyle(ScoutTheme.muted)
            }
            Text(card.title)
                .font(ScoutTheme.title(18))
                .foregroundStyle(ScoutTheme.ink)
                .fixedSize(horizontal: false, vertical: true)
            HStack(alignment: .firstTextBaseline, spacing: 8) {
                Text(price).font(ScoutTheme.label(16)).foregroundStyle(ScoutTheme.ink)
                if card.onSale, let was = card.compareAtPrice, let now = card.price, was > now {
                    Text(was.formatted(.currency(code: currency)))
                        .font(ScoutTheme.body(13))
                        .strikethrough()
                        .foregroundStyle(ScoutTheme.muted)
                }
            }
            if !card.priceDrop.isEmpty {
                Text(card.priceDrop).font(ScoutTheme.body(13)).foregroundStyle(ScoutTheme.sale)
            }
            if !card.stockNote.isEmpty {
                Text(card.stockNote).font(ScoutTheme.label(13)).foregroundStyle(ScoutTheme.sale)
            }
            if !card.reason.isEmpty {
                Text(card.reason)
                    .font(ScoutTheme.body())
                    .foregroundStyle(ScoutTheme.muted)
                    .fixedSize(horizontal: false, vertical: true)
            }
            if let url = URL(string: card.url), !card.url.isEmpty {
                Button(card.label.isEmpty ? "View in shop" : "View at \(card.label)") { openURL(url) }
                    .font(ScoutTheme.label(13))
                    .foregroundStyle(ScoutTheme.accent)
                    .buttonStyle(.borderless)
            }
            if mode == .decide {
                Button("Save to buy") { store.decide(card, decision: "yes", fromSale: fromSale) }
                    .buttonStyle(ScoutPrimaryButton())
                HStack {
                    Button("Good pick") { store.decide(card, decision: "good", fromSale: fromSale) }
                        .buttonStyle(ScoutSecondaryButton())
                    Button("Not for me") { asking = true }
                        .buttonStyle(ScoutSecondaryButton())
                }
            } else {
                Button("Remove") { store.unlike(card) }
                    .buttonStyle(ScoutSecondaryButton())
            }
        }
        .padding(16)
        .frame(maxWidth: .infinity, alignment: .leading)
        .background(ScoutTheme.card)
        .overlay(RoundedRectangle(cornerRadius: 16).stroke(ScoutTheme.line, lineWidth: 1))
        .clipShape(RoundedRectangle(cornerRadius: 16))
        .sheet(isPresented: $asking) {
            NotForMeSheet(card: card, fromSale: fromSale)
        }
        .swipeActions(edge: .leading, allowsFullSwipe: true) {
            if mode == .decide {
                Button("Save to buy") { store.decide(card, decision: "yes", fromSale: fromSale) }
                    .tint(ScoutTheme.accent)
            }
        }
        .swipeActions(edge: .trailing, allowsFullSwipe: false) {
            if mode == .decide {
                Button("Not for me") { asking = true }
                    .tint(ScoutTheme.sale)
            }
        }
    }

    @ViewBuilder private var photo: some View {
        // A clear frame keeps a wide shop photo from stretching the card past the screen.
        Color.clear
            .aspectRatio(4 / 5, contentMode: .fit)
            .overlay {
                if let url = URL(string: card.imageUrl), !card.imageUrl.isEmpty {
                    AsyncImage(url: url) { image in
                        image.resizable().scaledToFill()
                    } placeholder: {
                        ScoutTheme.missingPhoto
                    }
                } else {
                    ScoutTheme.missingPhoto
                }
            }
            .clipped()
            .clipShape(RoundedRectangle(cornerRadius: 12))
    }

    private var currency: String { card.currency.isEmpty ? "GBP" : card.currency }

    private var price: String {
        guard let price = card.price else { return "Price unknown" }
        return price.formatted(.currency(code: currency))
    }
}

struct NotForMeSheet: View {
    @EnvironmentObject private var store: ScoutStore
    @Environment(\.dismiss) private var dismiss
    let card: Card
    let fromSale: Bool
    @State private var note = ""
    @FocusState private var noteFocused: Bool

    var body: some View {
        NavigationStack {
            ScrollView {
                VStack(alignment: .leading, spacing: 16) {
                    Text(card.title)
                        .font(ScoutTheme.title(18))
                        .foregroundStyle(ScoutTheme.ink)
                        .fixedSize(horizontal: false, vertical: true)
                    Text("Why pass on this one?").font(ScoutTheme.title(22)).foregroundStyle(ScoutTheme.ink)
                    Text("Optional. A short note helps your scout adjust future picks.")
                        .font(ScoutTheme.body())
                        .foregroundStyle(ScoutTheme.muted)
                        .fixedSize(horizontal: false, vertical: true)
                    ZStack(alignment: .topLeading) {
                        if note.isEmpty {
                            Text("Optional note")
                                .font(ScoutTheme.body(17))
                                .foregroundStyle(ScoutTheme.muted)
                                .padding(.horizontal, 16)
                                .padding(.vertical, 16)
                        }
                        TextEditor(text: $note)
                            .font(ScoutTheme.body(17))
                            .foregroundStyle(ScoutTheme.ink)
                            .scrollContentBackground(.hidden)
                            .focused($noteFocused)
                            .padding(.horizontal, 12)
                            .padding(.vertical, 8)
                    }
                    .frame(maxWidth: .infinity, minHeight: 160, alignment: .topLeading)
                    .background(ScoutTheme.card)
                    .overlay(RoundedRectangle(cornerRadius: 12).stroke(ScoutTheme.line, lineWidth: 1))
                    .clipShape(RoundedRectangle(cornerRadius: 12))
                    .contentShape(Rectangle())
                    .onTapGesture { noteFocused = true }
                }
                .padding(20)
            }
            .scrollDismissesKeyboard(.interactively)
            .safeAreaInset(edge: .bottom) {
                VStack(spacing: 8) {
                    Button("Just pass") { send("") }
                        .font(ScoutTheme.label(17))
                        .foregroundStyle(ScoutTheme.accent)
                        .frame(maxWidth: .infinity, minHeight: 48)
                    Button("Send") { send(note.trimmingCharacters(in: .whitespacesAndNewlines)) }
                        .buttonStyle(ScoutPrimaryButton())
                }
                .padding(.horizontal, 20)
                .padding(.top, 8)
                .padding(.bottom, 12)
                .background(ScoutTheme.bg)
            }
            .background(ScoutTheme.bg)
            .navigationTitle("Not for me")
            .navigationBarTitleDisplayMode(.inline)
            .toolbarBackground(ScoutTheme.bg, for: .navigationBar)
            .toolbarBackground(.visible, for: .navigationBar)
            .toolbar {
                ToolbarItem(placement: .cancellationAction) {
                    Button("Cancel") { dismiss() }
                        .font(ScoutTheme.label(17))
                        .frame(minWidth: 72, minHeight: 44)
                }
                ToolbarItemGroup(placement: .keyboard) {
                    Spacer()
                    Button("Send") { send(note.trimmingCharacters(in: .whitespacesAndNewlines)) }
                        .font(ScoutTheme.label(17))
                }
            }
        }
        .presentationDetents([.large])
    }

    private func send(_ reason: String) {
        store.decide(card, decision: "no", reason: reason, fromSale: fromSale)
        dismiss()
    }
}

struct FeedbackView: View {
    @EnvironmentObject private var store: ScoutStore

    var body: some View {
        NavigationStack {
            List {
                Text("Feedback")
                    .font(ScoutTheme.display(28))
                    .foregroundStyle(ScoutTheme.ink)
                    .listRowBackground(Color.clear)
                if store.offline || !store.queue.isEmpty {
                    Text(store.offline ? "Offline. Changes are saved on this phone." : "Sending saved changes…")
                        .font(ScoutTheme.body(13))
                        .foregroundStyle(ScoutTheme.muted)
                }
                if store.state?.status.reviewing == true {
                    Text("Looking over your recent answers…").font(ScoutTheme.body()).foregroundStyle(ScoutTheme.muted)
                }
                if let tweaks = store.state?.tweaks, !tweaks.isEmpty {
                    Section("Suggested tweaks") {
                        ForEach(tweaks) { tweak in
                            VStack(alignment: .leading, spacing: 8) {
                                Text(tweak.title).font(ScoutTheme.title(18))
                                Text(tweak.why).font(ScoutTheme.body()).foregroundStyle(ScoutTheme.muted)
                                HStack {
                                    Button(tweak.kind == "code" ? "Keep for later" : "Apply") { store.tweak(tweak, apply: true) }
                                        .buttonStyle(ScoutSecondaryButton())
                                    Button("Dismiss") { store.tweak(tweak, apply: false) }
                                        .buttonStyle(ScoutSecondaryButton())
                                }
                            }
                            .padding(.vertical, 4)
                        }
                    }
                }
                Section("Your responses") {
                    if let feedback = store.state?.feedback, !feedback.isEmpty {
                        ForEach(feedback) { item in
                            FeedbackRow(item: item)
                        }
                    } else {
                        Text(store.state?.feedback == nil ? "Pull to refresh to load your responses." : "No responses yet.")
                            .font(ScoutTheme.body())
                            .foregroundStyle(ScoutTheme.muted)
                    }
                }
                if !store.message.isEmpty { Text(store.message).font(ScoutTheme.body(13)).foregroundStyle(ScoutTheme.muted) }
            }
            .scrollContentBackground(.hidden)
            .background(ScoutTheme.bg)
            .listRowBackground(ScoutTheme.card)
            .toolbar(.hidden, for: .navigationBar)
            .refreshable { await store.refresh(); await store.flush() }
        }
    }
}

struct FeedbackRow: View {
    let item: FeedbackItem

    var body: some View {
        VStack(alignment: .leading, spacing: 6) {
            Text(item.title).font(ScoutTheme.title(18)).foregroundStyle(ScoutTheme.ink)
            Text(meta).font(ScoutTheme.body(12)).foregroundStyle(ScoutTheme.muted)
            Text(item.decisionLabel).font(ScoutTheme.label(14)).foregroundStyle(ScoutTheme.ink)
            if !item.reason.isEmpty {
                Text("“\(item.reason)”").font(ScoutTheme.body())
            }
            if item.unclear {
                Text("Could not interpret this reason.").font(ScoutTheme.body(13)).foregroundStyle(ScoutTheme.sale)
            } else if !item.interpretation.isEmpty {
                Text(item.interpretation).font(ScoutTheme.body(13)).foregroundStyle(ScoutTheme.muted)
            }
            if item.changes.isEmpty {
                Text("Nothing changed").font(ScoutTheme.body(12)).foregroundStyle(ScoutTheme.muted)
            } else {
                Text(item.changes.map(changeText).joined(separator: "  "))
                    .font(ScoutTheme.body(12))
                    .foregroundStyle(ScoutTheme.muted)
            }
            if let url = URL(string: item.url), !item.url.isEmpty {
                Link("View in shop", destination: url)
                    .font(ScoutTheme.label(13))
            }
        }
        .padding(.vertical, 4)
    }

    private var meta: String {
        var parts = [item.brand, item.source, item.when].filter { !$0.isEmpty }
        if let price = item.price {
            parts.insert(price.formatted(.currency(code: item.currency.isEmpty ? "GBP" : item.currency)), at: min(1, parts.count))
        }
        return parts.joined(separator: " · ")
    }

    private func changeText(_ change: ScoreChange) -> String {
        let sign = change.change > 0 ? "+" : "−"
        return "\(change.tag) \(sign)\(String(format: "%.1f", abs(change.change)))"
    }
}

struct ProfileView: View {
    @EnvironmentObject private var store: ScoutStore
    @State private var note = ""

    var body: some View {
        NavigationStack {
            Form {
                Text("Profile")
                    .font(ScoutTheme.display(28))
                    .foregroundStyle(ScoutTheme.ink)
                    .listRowBackground(Color.clear)
                if let profile = store.state?.profile {
                    if !profile.summary.isEmpty { Text(profile.summary).font(ScoutTheme.body()) }
                    ForEach(profile.fields.keys.sorted(), id: \.self) { key in
                        if let value = profile.fields[key], !value.isEmpty {
                            LabeledContent(profile.labels?[key] ?? key.replacingOccurrences(of: "_", with: " "), value: value)
                                .font(ScoutTheme.body())
                        }
                    }
                }
                Section("Update") {
                    TextField("e.g. I need fewer shirts for now", text: $note, axis: .vertical)
                        .font(ScoutTheme.body())
                    Button("Save note") {
                        store.note(note)
                        note = ""
                    }
                    .disabled(note.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty)
                }
                if !store.message.isEmpty { Text(store.message).font(ScoutTheme.body(13)).foregroundStyle(ScoutTheme.muted) }
                Button("Sign out", role: .destructive) { store.signOut() }
            }
            .scrollContentBackground(.hidden)
            .background(ScoutTheme.bg)
            .listRowBackground(ScoutTheme.card)
            .toolbar(.hidden, for: .navigationBar)
        }
    }
}
