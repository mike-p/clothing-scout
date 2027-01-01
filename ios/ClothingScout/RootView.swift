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
                    ShopsView()
                        .tabItem { Label("Shops", systemImage: "storefront") }
                        .tag(ScoutTab.shops)
                    ProfileView()
                        .tabItem { Label("Profile", systemImage: "person") }
                        .tag(ScoutTab.profile)
                        .badge((store.state?.status.tweaks ?? 0) + (store.state?.status.errors ?? 0))
                }
                .onAppear { store.markSeen(tab) }
                .onChange(of: tab) { store.markSeen(tab) }
                .onChange(of: store.state?.status.new) { store.markSeen(tab) }
                .onChange(of: store.state?.status.drops) { store.markSeen(tab) }
                .toolbarBackground(ScoutTheme.card, for: .tabBar)
                .toolbarBackground(.visible, for: .tabBar)
                .toolbarColorScheme(.light, for: .tabBar)
                .overlay(alignment: .bottom) { MessageBar().padding(.bottom, 58) }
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
                    .listRowInsets(EdgeInsets(top: 8, leading: 0, bottom: 4, trailing: 0))
                if store.offline || store.trouble || !store.queue.isEmpty {
                    Text(store.offline ? "Offline. Changes are saved on this phone." : store.trouble ? "The scout had a problem. Changes are saved on this phone." : "Sending \(store.queue.count) saved change\(store.queue.count == 1 ? "" : "s")…")
                        .font(ScoutTheme.body(13))
                        .foregroundStyle(ScoutTheme.muted)
                        .listRowBackground(Color.clear)
                        .listRowSeparator(.hidden)
                        .listRowInsets(EdgeInsets(top: 8, leading: 0, bottom: 8, trailing: 0))
                }
                if title == "Suggestions" {
                    if store.searching {
                        SearchingCard()
                            .listRowBackground(Color.clear)
                            .listRowSeparator(.hidden)
                            .listRowInsets(EdgeInsets(top: 8, leading: 0, bottom: 8, trailing: 0))
                    } else {
                        Toggle("Search the wider web", isOn: $wide)
                            .font(ScoutTheme.body())
                            .foregroundStyle(ScoutTheme.ink)
                            .tint(ScoutTheme.accent)
                            .cardRow()
                        Button("Get suggestions") { store.generate(wide: wide) }
                            .buttonStyle(ScoutPrimaryButton())
                            .listRowBackground(Color.clear)
                            .listRowSeparator(.hidden)
                        .listRowInsets(EdgeInsets(top: 8, leading: 0, bottom: 8, trailing: 0))
                    }
                    if !cards.isEmpty {
                        Text("Swipe right to save · left to pass")
                            .font(ScoutTheme.body(13))
                            .foregroundStyle(ScoutTheme.muted)
                            .listRowBackground(Color.clear)
                            .listRowSeparator(.hidden)
                        .listRowInsets(EdgeInsets(top: 8, leading: 0, bottom: 8, trailing: 0))
                    }
                }
                if title == "Sales" { SalesTools() }
                if title == "Shortlist" { ShortlistTools(hasItems: !cards.isEmpty) }
                if cards.isEmpty && (loading || (title == "Suggestions" && store.searching)) {
                    ForEach(0..<2, id: \.self) { _ in
                        PlaceholderCard()
                            .listRowBackground(Color.clear)
                            .listRowSeparator(.hidden)
                            .listRowInsets(EdgeInsets(top: 8, leading: 0, bottom: 8, trailing: 0))
                    }
                } else if cards.isEmpty {
                    Text(emptyText).font(ScoutTheme.body()).foregroundStyle(ScoutTheme.muted)
                        .listRowBackground(Color.clear)
                        .listRowSeparator(.hidden)
                        .listRowInsets(EdgeInsets(top: 8, leading: 0, bottom: 8, trailing: 0))
                }
                ForEach(Array(cards.enumerated()), id: \.element.id) { index, card in
                    ItemCard(card: card, mode: mode, fromSale: title == "Sales", position: title == "Suggestions" ? "\(index + 1) of \(cards.count)" : nil)
                        .listRowBackground(Color.clear)
                        .listRowSeparator(.hidden)
                        .listRowInsets(EdgeInsets(top: 8, leading: 0, bottom: 8, trailing: 0))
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

    /// Nothing saved on this phone and the first copy is still on its way.
    private var loading: Bool { store.state == nil && !store.offline }

    private var emptyText: String {
        if store.state == nil { return "Nothing saved on this phone yet." }
        switch title {
        case "Shortlist": return "Nothing saved yet. Choose Save to buy on Suggestions or Sales."
        case "Sales": return "No sale matches yet. Check shops to look for reductions."
        default: return "No open suggestions. Get a batch to see what the scout finds."
        }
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
        // The whole photo, on white, so sleeves are not cut off. The clear frame keeps a wide one inside the card.
        Color.clear
            .aspectRatio(4 / 5, contentMode: .fit)
            .overlay {
                if let url = URL(string: card.imageUrl), !card.imageUrl.isEmpty {
                    AsyncImage(url: url) { image in
                        image.resizable().scaledToFit()
                            .frame(maxWidth: .infinity, maxHeight: .infinity)
                            .background(.white)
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
