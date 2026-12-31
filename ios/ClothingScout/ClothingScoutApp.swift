import SwiftUI

@main
struct ClothingScoutApp: App {
    @StateObject private var store = ScoutStore()

    init() {
        ScoutTheme.applyChrome()
    }

    var body: some Scene {
        WindowGroup {
            RootView()
                .environmentObject(store)
                .tint(ScoutTheme.accent)
                .task { await store.start() }
        }
    }
}
