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
