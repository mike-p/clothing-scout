import CoreText
import SwiftUI
import UIKit

enum ScoutTheme {
    static let bg = Color(red: 0.965, green: 0.945, blue: 0.918)
    static let card = Color(red: 1.0, green: 0.992, blue: 0.976)
    static let ink = Color(red: 0.114, green: 0.106, blue: 0.094)
    static let muted = Color(red: 0.365, green: 0.341, blue: 0.306)
    static let line = Color(red: 0.867, green: 0.831, blue: 0.784)
    static let accent = Color(red: 0.173, green: 0.251, blue: 0.212)
    static let sale = Color(red: 0.541, green: 0.231, blue: 0.165)
    static let flash = Color(red: 0.933, green: 0.957, blue: 0.937)
    static let missingPhoto = Color(red: 0.933, green: 0.906, blue: 0.863)

    static func display(_ size: CGFloat) -> Font { .custom("Gelasio-Regular_Bold", size: size) }
    static func title(_ size: CGFloat) -> Font { .custom("Gelasio-Regular_SemiBold", size: size) }
    static func body(_ size: CGFloat = 15) -> Font { .custom("PTSans-Regular", size: size) }
    static func label(_ size: CGFloat = 15) -> Font { .custom("PTSans-Bold", size: size) }

    static func applyChrome() {
        registerFonts()
        // Fixed colours, so a dark phone appearance cannot turn the titles white.
        let ink = UIColor(red: 0.114, green: 0.106, blue: 0.094, alpha: 1)
        let muted = UIColor(red: 0.365, green: 0.341, blue: 0.306, alpha: 1)
        let card = UIColor(red: 1.0, green: 0.992, blue: 0.976, alpha: 1)
        let line = UIColor(red: 0.867, green: 0.831, blue: 0.784, alpha: 1)

        let nav = UINavigationBarAppearance()
        nav.configureWithTransparentBackground()
        nav.titleTextAttributes = [
            .font: UIFont(name: "PTSans-Bold", size: 17) ?? .boldSystemFont(ofSize: 17),
            .foregroundColor: ink,
        ]
        nav.largeTitleTextAttributes = [
            .font: UIFont(name: "Gelasio-Regular_Bold", size: 34) ?? .boldSystemFont(ofSize: 34),
            .foregroundColor: ink,
        ]
        UINavigationBar.appearance().standardAppearance = nav
        UINavigationBar.appearance().scrollEdgeAppearance = nav
        UINavigationBar.appearance().compactAppearance = nav

        let tab = UITabBarAppearance()
        tab.configureWithOpaqueBackground()
        tab.backgroundColor = card
        tab.shadowColor = line
        let item = UITabBarItemAppearance()
        item.normal.iconColor = muted
        item.normal.titleTextAttributes = [
            .font: UIFont(name: "PTSans-Regular", size: 10) ?? .systemFont(ofSize: 10),
            .foregroundColor: muted,
        ]
        item.selected.iconColor = ink
        item.selected.titleTextAttributes = [
            .font: UIFont(name: "PTSans-Bold", size: 10) ?? .boldSystemFont(ofSize: 10),
            .foregroundColor: ink,
        ]
        tab.stackedLayoutAppearance = item
        tab.inlineLayoutAppearance = item
        tab.compactInlineLayoutAppearance = item
        UITabBar.appearance().standardAppearance = tab
        UITabBar.appearance().scrollEdgeAppearance = tab
    }

    private static func registerFonts() {
        for name in ["Gelasio", "PTSans-Regular", "PTSans-Bold"] {
            guard let url = Bundle.main.url(forResource: name, withExtension: "ttf") else { continue }
            CTFontManagerRegisterFontsForURL(url as CFURL, .process, nil)
        }
    }
}

struct ScoutPrimaryButton: ButtonStyle {
    func makeBody(configuration: Configuration) -> some View {
        configuration.label
            .font(ScoutTheme.label())
            .foregroundStyle(.white)
            .frame(maxWidth: .infinity)
            .padding(.vertical, 14)
            .frame(minHeight: 52)
            .background(ScoutTheme.accent.opacity(configuration.isPressed ? 0.85 : 1))
            .clipShape(Capsule())
    }
}

/// Sits beside a title.
struct ScoutSmallButton: ButtonStyle {
    func makeBody(configuration: Configuration) -> some View {
        configuration.label
            .font(ScoutTheme.label(14))
            .foregroundStyle(.white)
            .padding(.horizontal, 16)
            .frame(minHeight: 44)
            .background(ScoutTheme.accent.opacity(configuration.isPressed ? 0.85 : 1))
            .clipShape(Capsule())
    }
}

struct ScoutSecondaryButton: ButtonStyle {
    func makeBody(configuration: Configuration) -> some View {
        configuration.label
            .font(ScoutTheme.label(15))
            .foregroundStyle(ScoutTheme.ink)
            .frame(maxWidth: .infinity, minHeight: 48)
            .padding(.horizontal, 12)
            .background(ScoutTheme.card)
            .overlay(Capsule().stroke(ScoutTheme.line, lineWidth: 1))
            .clipShape(Capsule())
            .opacity(configuration.isPressed ? 0.7 : 1)
    }
}
