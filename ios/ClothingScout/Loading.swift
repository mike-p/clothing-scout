import SwiftUI

struct ScreenTitle: View {
    let text: String
    init(_ text: String) { self.text = text }

    var body: some View {
        Text(text)
            .font(ScoutTheme.display(28))
            .foregroundStyle(ScoutTheme.ink)
            .accessibilityAddTraits(.isHeader)
            .listRowBackground(Color.clear)
            .listRowSeparator(.hidden)
            .rowSpacing(top: 8, bottom: 4)
    }
}

private struct RowMarginKey: EnvironmentKey { static let defaultValue: CGFloat = 0 }

extension EnvironmentValues {
    /// Space at each side of a row, for lists whose rows run to the edges of the screen.
    var rowMargin: CGFloat {
        get { self[RowMarginKey.self] }
        set { self[RowMarginKey.self] = newValue }
    }
}

private struct RowSpacing: ViewModifier {
    @Environment(\.rowMargin) private var margin
    let top: CGFloat
    let bottom: CGFloat

    func body(content: Content) -> some View {
        content.listRowInsets(EdgeInsets(top: top, leading: margin, bottom: bottom, trailing: margin))
    }
}

extension View {
    func rowSpacing(top: CGFloat, bottom: CGFloat) -> some View { modifier(RowSpacing(top: top, bottom: bottom)) }

    func scoutList() -> some View {
        scrollContentBackground(.hidden)
            .background(ScoutTheme.bg)
            .toolbar(.hidden, for: .navigationBar)
    }

    /// A single control in a list of cards, with the same edges and corners as a card.
    func cardRow() -> some View {
        padding(.horizontal, 16)
            .padding(.vertical, 12)
            .background(ScoutTheme.card)
            .overlay(RoundedRectangle(cornerRadius: 16).stroke(ScoutTheme.line, lineWidth: 1))
            .clipShape(RoundedRectangle(cornerRadius: 16))
            .listRowBackground(Color.clear)
            .listRowSeparator(.hidden)
            .rowSpacing(top: 6, bottom: 6)
    }

    /// A screen opened from Profile, with a back button.
    func scoutDetail(_ title: String) -> some View {
        scrollContentBackground(.hidden)
            .background(ScoutTheme.bg)
            .navigationTitle(title)
            .navigationBarTitleDisplayMode(.inline)
            .toolbar(.visible, for: .navigationBar)
            .toolbarBackground(ScoutTheme.bg, for: .navigationBar)
            .toolbarBackground(.visible, for: .navigationBar)
    }
}

/// Shown on Suggestions while a search runs.
struct SearchingCard: View {
    var body: some View {
        HStack(alignment: .top, spacing: 14) {
            ProgressView().tint(ScoutTheme.accent).padding(.top, 3)
            VStack(alignment: .leading, spacing: 4) {
                Text("Searching the shops").font(ScoutTheme.title(18)).foregroundStyle(ScoutTheme.ink)
                Text("This usually takes a few minutes. You can use the other tabs, and new finds will appear here.")
                    .font(ScoutTheme.body())
                    .foregroundStyle(ScoutTheme.muted)
                    .fixedSize(horizontal: false, vertical: true)
            }
        }
        .padding(16)
        .frame(maxWidth: .infinity, alignment: .leading)
        .background(ScoutTheme.flash)
        .clipShape(RoundedRectangle(cornerRadius: 16))
        .accessibilityElement(children: .combine)
    }
}

/// The outline of an item card, gently fading while the real ones load.
struct PlaceholderCard: View {
    @Environment(\.accessibilityReduceMotion) private var reduceMotion
    @State private var faded = false

    var body: some View {
        VStack(alignment: .leading, spacing: 12) {
            RoundedRectangle(cornerRadius: 12).aspectRatio(4 / 3, contentMode: .fit)
            Capsule().frame(width: 110, height: 12)
            Capsule().frame(width: 230, height: 18)
            Capsule().frame(width: 70, height: 16)
        }
        .foregroundStyle(ScoutTheme.missingPhoto)
        .opacity(faded ? 0.45 : 1)
        .padding(16)
        .frame(maxWidth: .infinity, alignment: .leading)
        .background(ScoutTheme.card)
        .overlay(RoundedRectangle(cornerRadius: 16).stroke(ScoutTheme.line, lineWidth: 1))
        .clipShape(RoundedRectangle(cornerRadius: 16))
        .accessibilityHidden(true)
        .onAppear {
            guard !reduceMotion else { return }
            withAnimation(.easeInOut(duration: 0.9).repeatForever(autoreverses: true)) { faded = true }
        }
    }
}

/// Loading, or why it did not load, for screens that use `store.extras`.
struct ExtrasWaiting: View {
    @EnvironmentObject private var store: ScoutStore

    var body: some View {
        Group {
            if store.extrasFailed {
                VStack(alignment: .leading, spacing: 10) {
                    Text("This could not be loaded.").font(ScoutTheme.body()).foregroundStyle(ScoutTheme.muted)
                    Button("Try again") {
                        store.extrasFailed = false
                        Task { await store.loadExtras() }
                    }
                    .buttonStyle(ScoutSecondaryButton())
                }
            } else {
                HStack(spacing: 12) {
                    ProgressView().tint(ScoutTheme.accent)
                    Text("Loading…").font(ScoutTheme.body()).foregroundStyle(ScoutTheme.muted)
                }
            }
        }
        .listRowBackground(Color.clear)
        .listRowSeparator(.hidden)
    }
}

/// A button for a job on the server, which shows that it is under way.
struct WorkButton: View {
    @EnvironmentObject private var store: ScoutStore
    let title: String
    let working: String
    let type: String

    var body: some View {
        let waiting = store.isWaiting(type)
        Button { store.run(type) } label: {
            HStack(spacing: 10) {
                if waiting && !store.offline { ProgressView().tint(ScoutTheme.accent) }
                Text(waiting ? (store.offline ? "Waiting for a connection" : working) : title)
            }
        }
        .buttonStyle(ScoutSecondaryButton())
        .disabled(waiting)
        .listRowBackground(Color.clear)
        .listRowSeparator(.hidden)
        .rowSpacing(top: 6, bottom: 6)
    }
}

/// Says what the last change did, on whichever tab is open, then goes away.
struct MessageBar: View {
    @EnvironmentObject private var store: ScoutStore

    var body: some View {
        Group {
            if !store.message.isEmpty {
                Text(store.message)
                    .font(ScoutTheme.body(14))
                    .foregroundStyle(.white)
                    .lineLimit(5)
                    .padding(.horizontal, 16)
                    .padding(.vertical, 12)
                    .background(ScoutTheme.ink)
                    .clipShape(RoundedRectangle(cornerRadius: 14))
                    .padding(.horizontal, 16)
                    .onTapGesture { store.message = "" }
                    .task(id: store.message) {
                        AccessibilityNotification.Announcement(store.message).post()
                        do { try await Task.sleep(for: .seconds(5)) } catch { return }
                        store.message = ""
                    }
                    .transition(.opacity)
            }
        }
        .animation(.easeOut(duration: 0.2), value: store.message)
    }
}
