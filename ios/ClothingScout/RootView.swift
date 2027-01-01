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
    @State private var tops = CardTops()
    @Environment(\.accessibilityReduceMotion) private var reduceMotion

    var body: some View {
        NavigationStack {
            ScrollViewReader { proxy in
            List {
                HStack {
                    Text(title)
                        .font(ScoutTheme.display(28))
                        .foregroundStyle(ScoutTheme.ink)
                    Spacer(minLength: 12)
                    // Small while there are picks to look at, so they come first. The full button is for an empty list.
                    if title == "Suggestions", !cards.isEmpty, !store.searching {
                        Button { store.generate() } label: { HStack(spacing: 6) { Image(systemName: "sparkles"); Text("Get more") } }
                            .buttonStyle(ScoutSmallButton())
                    }
                }
                    .listRowBackground(Color.clear)
                    .listRowSeparator(.hidden)
                    .rowSpacing(top: 8, bottom: 4)
                    .id("top")
                if title == "Sales", let set = store.state?.salesSet, !cards.isEmpty { SalesCount(left: cards.count, set: set) }
                // Ordinary sending is not mentioned here: a line that comes and goes would move the whole list.
                if store.offline || store.trouble {
                    Text(store.offline ? "Offline. Changes are saved on this phone." : "The scout had a problem. Changes are saved on this phone.")
                        .font(ScoutTheme.body(13))
                        .foregroundStyle(ScoutTheme.muted)
                        .listRowBackground(Color.clear)
                        .listRowSeparator(.hidden)
                        .rowSpacing(top: 8, bottom: 8)
                }
                if title == "Suggestions" {
                    if store.searching {
                        SearchingCard()
                            .listRowBackground(Color.clear)
                            .listRowSeparator(.hidden)
                            .rowSpacing(top: 8, bottom: 8)
                    } else if cards.isEmpty {
                        Button("Get suggestions") { store.generate() }
                            .buttonStyle(ScoutPrimaryButton())
                            .listRowBackground(Color.clear)
                            .listRowSeparator(.hidden)
                            .rowSpacing(top: 8, bottom: 8)
                    }
                    if !cards.isEmpty {
                        Text("Swipe right to save, left to pass.")
                            .font(ScoutTheme.body())
                            .foregroundStyle(ScoutTheme.muted)
                            .listRowBackground(Color.clear)
                            .listRowSeparator(.hidden)
                            .rowSpacing(top: 0, bottom: 8)
                    }
                }
                if title == "Sales" { SalesTools() }
                if title == "Shortlist" { ShortlistTools(hasItems: !cards.isEmpty) }
                if cards.isEmpty && (loading || (title == "Suggestions" && store.searching)) {
                    ForEach(0..<2, id: \.self) { _ in
                        PlaceholderCard()
                            .listRowBackground(Color.clear)
                            .listRowSeparator(.hidden)
                            .rowSpacing(top: 8, bottom: 8)
                    }
                } else if cards.isEmpty && !(title == "Sales" && (store.state?.salesSet?.more ?? 0) > 0) {
                    Text(emptyText).font(ScoutTheme.body()).foregroundStyle(ScoutTheme.muted)
                        .listRowBackground(Color.clear)
                        .listRowSeparator(.hidden)
                        .rowSpacing(top: 8, bottom: 8)
                }
                ForEach(Array(cards.enumerated()), id: \.element.key) { index, card in
                    ItemCard(card: card, mode: mode, position: title != "Shortlist" ? "\(index + 1) of \(cards.count)" : nil) { decision, reason in
                        answer(card, decision: decision, reason: reason, proxy: proxy)
                    } onSwipe: { decision in
                        answerBySwipe(card, decision: decision, proxy: proxy)
                    }
                        .onGeometryChange(for: CGFloat.self) { $0.frame(in: .named("cards")).minY } action: { tops.values[card.key] = $0 }
                        .id(card.key)
                        .listRowBackground(Color.clear)
                        .listRowSeparator(.hidden)
                        .rowSpacing(top: 8, bottom: 8)
                }
                if title == "Sales", let set = store.state?.salesSet, set.total > 0 || set.size > 0 { SalesEnd(left: cards.count, set: set) }
            }
            .scrollContentBackground(.hidden)
            .background(ScoutTheme.bg)
            .toolbar(.hidden, for: .navigationBar)
            .coordinateSpace(name: "cards")
            .onChange(of: store.state?.salesSet?.pickedAt) {
                if title == "Sales" { withAnimation { proxy.scrollTo("top", anchor: .top) } }
            }
            // Rows run edge to edge, so a card can slide right off the screen.
            .listStyle(.plain)
            .environment(\.rowMargin, 20)
            .environment(\.defaultMinListRowHeight, 0)
            // Keeps cards from showing behind the clock.
            .safeAreaInset(edge: .top, spacing: 0) { Color.clear.frame(height: 0).background(ScoutTheme.bg, ignoresSafeAreaEdges: .top) }
            .refreshable {
                await store.refresh()
                await store.flush()
            }
            }
        }
    }

    /// Confirms on the card, slides it off, then brings the next one up into its place.
    private func answer(_ card: Card, decision: String, reason: String, proxy: ScrollViewProxy) {
        guard store.leaving[card.key] == nil else { return }
        withAnimation(.spring(duration: 0.3, bounce: 0.35)) { send(card, decision: decision, reason: reason) }
        Task {
            // Long enough to read, and for the Not for me sheet to close.
            try? await Task.sleep(for: .seconds(decision == "no" ? 0.75 : 0.5))
            withAnimation(.easeIn(duration: 0.28)) { store.slideAway(card) }
            try? await Task.sleep(for: .seconds(0.3))
            closeGap(card, proxy: proxy)
        }
    }

    private func send(_ card: Card, decision: String, reason: String = "") {
        UIImpactFeedbackGenerator(style: decision == "no" || decision == "remove" ? .light : .medium).impactOccurred()
        if decision == "remove" {
            store.unlike(card)
        } else {
            store.decide(card, decision: decision, reason: reason, fromSale: title == "Sales")
        }
    }

    /// The swipe has already moved the card away, so only the gap is left to close.
    private func answerBySwipe(_ card: Card, decision: String, proxy: ScrollViewProxy) {
        guard store.leaving[card.key] == nil else { return }
        send(card, decision: decision)
        closeGap(card, proxy: proxy)
    }

    private func closeGap(_ card: Card, proxy: ScrollViewProxy) {
        // The buttons are at the bottom of a tall card, so start the next one from its top rather than part way down.
        let index = cards.firstIndex { $0.key == card.key }
        let next = index.flatMap { i in cards[(i + 1)...].first { store.leaving[$0.key] == nil } }
        let startAtTop = (tops.values[card.key] ?? 0) < 0
        withAnimation(reduceMotion ? .easeOut(duration: 0.2) : .spring(duration: 0.5, bounce: 0.12)) {
            store.finishLeaving(card)
            if startAtTop, let next { proxy.scrollTo(next.key, anchor: .top) }
        }
        tops.values[card.key] = nil
        Task {
            try? await Task.sleep(for: .seconds(0.7))
            store.forgetDeparture(card)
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

/// Where each card is on screen. Not observed, so scrolling does not redraw the list.
final class CardTops {
    var values: [String: CGFloat] = [:]
}

struct ItemCard: View {
    @EnvironmentObject private var store: ScoutStore
    @Environment(\.openURL) private var openURL
    let card: Card
    let mode: CardMode
    var position: String?
    let onAnswer: (_ decision: String, _ reason: String) -> Void
    let onSwipe: (_ decision: String) -> Void
    @State private var asking = false
    @Environment(\.accessibilityReduceMotion) private var reduceMotion

    private var departure: Departure? { store.leaving[card.key] }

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
                if let position { Text(position).font(ScoutTheme.body(12)).foregroundStyle(ScoutTheme.muted).contentTransition(.numericText()) }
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
                Button { openURL(url) } label: {
                    HStack(spacing: 4) {
                        Text(card.label.isEmpty ? "View in shop" : "View at \(card.label)")
                        Image(systemName: "arrow.up.right").imageScale(.small).accessibilityHidden(true)
                    }
                }
                    .font(ScoutTheme.label(13))
                    .foregroundStyle(ScoutTheme.accent)
                    .buttonStyle(.borderless)
            }
            buttons
                .opacity(departure == nil ? 1 : 0)
                .overlay {
                    if let departure {
                        DepartureLabel(departure: departure)
                            .transition(.scale(scale: 0.85).combined(with: .opacity))
                    }
                }
        }
        .padding(16)
        .frame(maxWidth: .infinity, alignment: .leading)
        .background(ScoutTheme.card)
        .overlay(RoundedRectangle(cornerRadius: 16).stroke(departure?.colour ?? ScoutTheme.line, lineWidth: departure == nil ? 1 : 2))
        .clipShape(RoundedRectangle(cornerRadius: 16))
        .rotationEffect(.degrees(slide == 0 ? 0 : slide > 0 ? 4 : -4))
        .offset(x: slide)
        .opacity(reduceMotion && departure?.moving == true ? 0 : 1)
        .allowsHitTesting(departure == nil)
        .sheet(isPresented: $asking) {
            NotForMeSheet(card: card) { onAnswer("no", $0) }
        }
        .swipeActions(edge: .leading, allowsFullSwipe: true) {
            if mode == .decide {
                // Destructive, so the row carries on off the screen instead of springing back first.
                Button("Save to buy", role: .destructive) { onSwipe("yes") }
                    .tint(ScoutTheme.accent)
            }
        }
        .swipeActions(edge: .trailing, allowsFullSwipe: true) {
            if mode == .decide {
                // Not destructive: the card waits in place while it asks why, and stays if that is cancelled.
                Button("Not for me", systemImage: "hand.thumbsdown") { asking = true }
                    .tint(ScoutTheme.sale)
            } else {
                Button("Remove", role: .destructive) { onSwipe("remove") }
                    .tint(ScoutTheme.sale)
            }
        }
    }

    private var slide: CGFloat {
        guard let departure, departure.moving, !reduceMotion else { return 0 }
        return departure.toRight ? 480 : -480
    }

    private var buttons: some View {
        VStack(spacing: 12) {
            if mode == .decide {
                Button("Save to buy") { onAnswer("yes", "") }
                    .buttonStyle(ScoutPrimaryButton())
                HStack {
                    Button("Good pick", systemImage: "hand.thumbsup") { onAnswer("good", "") }
                        .buttonStyle(ScoutSecondaryButton())
                    Button("Not for me", systemImage: "hand.thumbsdown") { asking = true }
                        .buttonStyle(ScoutSecondaryButton())
                }
            } else {
                Button("Remove") { onAnswer("remove", "") }
                    .buttonStyle(ScoutSecondaryButton())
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

/// Takes the place of a card's buttons once it is answered.
struct DepartureLabel: View {
    let departure: Departure
    @State private var bounce = false

    var body: some View {
        Label(departure.text, systemImage: departure.symbol)
            .font(ScoutTheme.label(17))
            .symbolEffect(.bounce, value: bounce)
            .foregroundStyle(.white)
            .frame(maxWidth: .infinity, maxHeight: .infinity)
            .background(departure.colour)
            .clipShape(RoundedRectangle(cornerRadius: 24))
            .onAppear { bounce = true }
    }
}

struct NotForMeSheet: View {
    @Environment(\.dismiss) private var dismiss
    let card: Card
    let onPass: (_ reason: String) -> Void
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
        onPass(reason)
        dismiss()
    }
}
