import SwiftUI

@main
struct ClothingScoutApp: App {
    @StateObject private var store = ScoutStore()

    var body: some Scene {
        WindowGroup {
            RootView()
                .environmentObject(store)
                .task { await store.start() }
        }
    }
}
