import SwiftUI

/// The same groups as the website's Shops page.
struct ShopsView: View {
    @EnvironmentObject private var store: ScoutStore

    var body: some View {
        NavigationStack {
            List {
                ScreenTitle("Shops")
                if let groups = store.extras?.shops {
                    ForEach(groups) { group in
                        Section {
                            ForEach(group.shops, id: \.self) { ShopRow(shop: $0) }
                        } header: {
                            VStack(alignment: .leading, spacing: 2) {
                                Text("\(group.title) (\(group.shops.count))").font(ScoutTheme.title(18)).foregroundStyle(ScoutTheme.ink)
                                Text(group.about).font(ScoutTheme.body(13)).foregroundStyle(ScoutTheme.muted)
                            }
                            .textCase(nil)
                            .padding(.bottom, 4)
                        }
                        .listRowBackground(ScoutTheme.card)
                    }
                } else {
                    ExtrasWaiting()
                }
            }
            .scoutList()
            .refreshable { await store.loadExtras() }
        }
        .task { await store.loadExtras() }
    }
}

struct ShopRow: View {
    let shop: Shop

    var body: some View {
        VStack(alignment: .leading, spacing: 4) {
            if let url = URL(string: shop.url), !shop.url.isEmpty {
                Link(destination: url) {
                    HStack(alignment: .firstTextBaseline) {
                        Text(shop.name).font(ScoutTheme.label(16)).multilineTextAlignment(.leading)
                        Spacer()
                        Image(systemName: "arrow.up.right").font(.caption)
                    }
                    .foregroundStyle(ScoutTheme.accent)
                }
                .accessibilityHint("Opens the shop")
            } else {
                Text(shop.name).font(ScoutTheme.label(16)).foregroundStyle(ScoutTheme.ink)
            }
            ForEach([shop.facts, shop.note].filter { !$0.isEmpty }, id: \.self) {
                Text($0).font(ScoutTheme.body(13)).foregroundStyle(ScoutTheme.muted)
            }
        }
        .padding(.vertical, 2)
    }
}

/// "Check shops now" and what the last check found.
struct SalesTools: View {
    @EnvironmentObject private var store: ScoutStore

    var body: some View {
        Group {
            WorkButton(title: "Check shops now", working: "Checking shops…", type: "check_shops")
            if let report = store.extras?.report, !report.isEmpty {
                DisclosureGroup("Last shop check") {
                    ForEach(report, id: \.self) { row in
                        VStack(alignment: .leading, spacing: 2) {
                            Text(row.title).font(ScoutTheme.label(14)).foregroundStyle(ScoutTheme.ink)
                            Text(row.text).font(ScoutTheme.body(13)).foregroundStyle(ScoutTheme.muted)
                        }
                    }
                }
                .font(ScoutTheme.body())
                .foregroundStyle(ScoutTheme.ink)
                .cardRow()
            }
        }
        .task { if store.extras == nil { await store.loadExtras() } }
    }
}

/// Says how big today's set is, under the Sales title.
struct SalesCount: View {
    let left: Int
    let set: SalesSet

    var body: some View {
        Text("\(left < set.size ? "\(left) left of \(set.size)" : "\(left) picked for you"), from \(set.total) sale items. A fresh set each day.")
            .font(ScoutTheme.body())
            .foregroundStyle(ScoutTheme.muted)
            .contentTransition(.numericText())
            .listRowBackground(Color.clear)
            .listRowSeparator(.hidden)
            .rowSpacing(top: 0, bottom: 8)
    }
}

/// The end of the Sales list: a place to stop, with more only if asked for.
struct SalesEnd: View {
    let left: Int
    let set: SalesSet

    var body: some View {
        VStack(alignment: .leading, spacing: 6) {
            Text(left == 0 ? "All done for today" : "That’s today’s set")
                .font(ScoutTheme.title(20))
                .foregroundStyle(ScoutTheme.ink)
            Text(set.more > 0
                ? "\(set.more) more sale item\(set.more == 1 ? " matches" : "s match") your profile. There’s a fresh set tomorrow, or you can see more now."
                : "You’ve seen everything in the sales that matches your profile.")
                .font(ScoutTheme.body())
                .foregroundStyle(ScoutTheme.muted)
                .fixedSize(horizontal: false, vertical: true)
        }
        .frame(maxWidth: .infinity, alignment: .leading)
        .listRowBackground(Color.clear)
        .listRowSeparator(.hidden)
        .rowSpacing(top: 16, bottom: 8)
        if set.more > 0 {
            WorkButton(title: left == 0 ? "Show \(min(20, set.more)) more" : "Show \(min(20, set.more)) different ones", working: "Picking…", type: "more_sales")
        }
    }
}

/// "Check prices now" and the address for price-drop emails.
struct ShortlistTools: View {
    @EnvironmentObject private var store: ScoutStore
    let hasItems: Bool
    @State private var email = ""
    @State private var editing = false

    var body: some View {
        Group {
            if hasItems {
                WorkButton(title: "Check prices now", working: "Checking prices…", type: "check_prices")
            }
            if let saved = store.extras?.alertEmail {
                Button { email = saved; editing = true } label: {
                    HStack {
                        Text(saved.isEmpty ? "Email me when a price drops" : "Price drops go to \(saved)")
                            .font(ScoutTheme.body()).foregroundStyle(ScoutTheme.ink)
                        Spacer()
                        Text(saved.isEmpty ? "Set up" : "Change").font(ScoutTheme.label()).foregroundStyle(ScoutTheme.accent)
                    }
                }
                .buttonStyle(.borderless)
                .cardRow()
            }
        }
        .task { if store.extras == nil { await store.loadExtras() } }
        .alert("Price-drop emails", isPresented: $editing) {
            TextField("Email", text: $email)
                .textInputAutocapitalization(.never)
                .keyboardType(.emailAddress)
                .autocorrectionDisabled()
            Button("Save") { store.saveAlert(email: email.trimmingCharacters(in: .whitespacesAndNewlines)) }
            Button("Cancel", role: .cancel) {}
        } message: {
            Text("Leave it empty to stop the emails.")
        }
    }
}
