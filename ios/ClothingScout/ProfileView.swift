import SwiftUI

struct ProfileView: View {
    @EnvironmentObject private var store: ScoutStore
    @State private var note = ""

    var body: some View {
        NavigationStack {
            Form {
                ScreenTitle("Profile")
                Section {
                    NavigationLink { FeedbackView() } label: { row("Feedback", count: store.state?.status.tweaks ?? 0) }
                    NavigationLink { BrandsView() } label: { row("Brands") }
                    NavigationLink { NotesView() } label: { row("Your updates") }
                    NavigationLink { ScoresView() } label: { row("Preference scores") }
                    NavigationLink { WardrobeView() } label: { row("Wardrobe history") }
                    NavigationLink { ErrorsView() } label: { row("Recent errors", count: store.state?.status.errors ?? 0) }
                }
                Section("Update your profile") {
                    TextField("e.g. I need fewer shirts for now", text: $note, axis: .vertical)
                        .font(ScoutTheme.body())
                    Button(store.isWaiting("note") && !store.offline ? "Updating…" : "Update profile") {
                        store.note(note)
                        note = ""
                    }
                    .disabled(note.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty)
                }
                if let profile = store.state?.profile {
                    Section("Your brief") {
                        if !profile.summary.isEmpty { Text(profile.summary).font(ScoutTheme.body()) }
                        ForEach(profile.fields.keys.sorted(), id: \.self) { key in
                            if let value = profile.fields[key], !value.isEmpty {
                                LabeledContent(profile.labels?[key] ?? key.replacingOccurrences(of: "_", with: " "), value: value)
                                    .font(ScoutTheme.body())
                            }
                        }
                    }
                }
                Button("Sign out", role: .destructive) { store.signOut() }
            }
            .scoutList()
            .refreshable { await store.refresh(); await store.flush(); await store.loadExtras() }
        }
    }

    private func row(_ title: String, count: Int = 0) -> some View {
        Text(title).font(ScoutTheme.body(16)).foregroundStyle(ScoutTheme.ink).badge(count)
    }
}

struct FeedbackView: View {
    @EnvironmentObject private var store: ScoutStore
    @State private var filter = ""
    @State private var limit = 20
    @State private var showOlder = false
    @State private var correcting: FeedbackItem?

    var body: some View {
        List {
            Section("Suggested tweaks") {
                if store.state?.status.reviewing == true {
                    HStack(spacing: 12) {
                        ProgressView().tint(ScoutTheme.accent)
                        Text("Looking over your feedback…").font(ScoutTheme.body()).foregroundStyle(ScoutTheme.muted)
                    }
                } else if store.state?.claude == true {
                    WorkButton(title: "Review my feedback", working: "Starting…", type: "review_feedback")
                }
                ForEach(store.state?.tweaks ?? []) { tweak in
                    VStack(alignment: .leading, spacing: 8) {
                        Text(tweak.title).font(ScoutTheme.title(18))
                        Text(tweak.why).font(ScoutTheme.body()).foregroundStyle(ScoutTheme.muted)
                        if let details = tweak.details, !details.isEmpty {
                            Text(details).font(ScoutTheme.body(13)).foregroundStyle(ScoutTheme.muted)
                        }
                        HStack {
                            Button(tweak.kind == "code" ? "Keep for later" : "Apply") { store.tweak(tweak, apply: true) }
                                .buttonStyle(ScoutSecondaryButton())
                            Button("Dismiss") { store.tweak(tweak, apply: false) }
                                .buttonStyle(ScoutSecondaryButton())
                        }
                    }
                    .padding(.vertical, 4)
                }
                if store.state?.tweaks.isEmpty != false {
                    Text("No tweaks to look at. The scout reviews your feedback after every few responses.")
                        .font(ScoutTheme.body(13)).foregroundStyle(ScoutTheme.muted)
                }
            }
            if let kept = store.extras?.kept, !kept.isEmpty {
                Section("Kept for later") {
                    ForEach(kept) { tweak in
                        VStack(alignment: .leading, spacing: 4) {
                            Text(tweak.title).font(ScoutTheme.label())
                            Text(tweak.why).font(ScoutTheme.body(13)).foregroundStyle(ScoutTheme.muted)
                            Button("Remove") { store.tweak(tweak, apply: false) }
                                .font(ScoutTheme.label(13)).foregroundStyle(ScoutTheme.accent).buttonStyle(.borderless)
                                .disabled(store.isWaiting("tweak"))
                        }
                    }
                }
            }
            Section("Your responses") {
                Picker("Show", selection: $filter) {
                    Text("All").tag("")
                    Text("Save").tag("yes")
                    Text("Good").tag("good")
                    Text("Not for me").tag("no")
                }
                .pickerStyle(.segmented)
                if let feedback = store.state?.feedback {
                    let matching = feedback.filter { filter.isEmpty || $0.decision == filter }
                    let recent = matching.filter { $0.older != true }
                    let listed = showOlder ? matching : recent
                    let hidden = matching.count - listed.count
                    if listed.isEmpty {
                        Text(hidden > 0 ? "No responses in the last 30 days." : "No responses yet.")
                            .font(ScoutTheme.body()).foregroundStyle(ScoutTheme.muted)
                    }
                    ForEach(listed.prefix(limit)) { item in
                        FeedbackRow(item: item, correct: { correcting = item })
                    }
                    if listed.count > limit {
                        Button("Show \(min(20, listed.count - limit)) more") { limit += 20 }
                            .buttonStyle(ScoutSecondaryButton())
                    } else if hidden > 0 {
                        Button("Show \(hidden) older than 30 days") {
                            limit = recent.count + 20
                            showOlder = true
                        }
                        .buttonStyle(ScoutSecondaryButton())
                    }
                } else {
                    Text("Pull to refresh to load your responses.").font(ScoutTheme.body()).foregroundStyle(ScoutTheme.muted)
                }
            }
        }
        .scoutDetail("Feedback")
        .onChange(of: filter) {
            limit = 20
            showOlder = false
        }
        .refreshable { await store.refresh(); await store.flush(); await store.loadExtras() }
        .task { await store.loadExtras() }
        .task(id: store.state?.status.reviewing) {
            while store.state?.status.reviewing == true {
                do { try await Task.sleep(for: .seconds(3)) } catch { return }
                await store.refresh()
            }
        }
        .sheet(item: $correcting) { CorrectSheet(item: $0) }
    }
}

struct FeedbackRow: View {
    @EnvironmentObject private var store: ScoutStore
    let item: FeedbackItem
    let correct: () -> Void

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
            Text(item.changes.isEmpty ? "Nothing changed" : item.changes.map(changeText).joined(separator: "  "))
                .font(ScoutTheme.body(12))
                .foregroundStyle(ScoutTheme.muted)
            if saving {
                Text("Saving your correction…").font(ScoutTheme.body(13)).foregroundStyle(ScoutTheme.muted)
            } else {
                HStack(spacing: 24) {
                    Button("Correct", action: correct)
                    Button("Undo") { store.undo(item) }
                    if let url = URL(string: item.url), !item.url.isEmpty {
                        Link(destination: url) {
                            HStack(spacing: 4) {
                                Text("View in shop")
                                Image(systemName: "arrow.up.right").imageScale(.small).accessibilityHidden(true)
                            }
                        }
                    }
                }
                .font(ScoutTheme.label(14))
                .foregroundStyle(ScoutTheme.accent)
                .buttonStyle(.borderless)
                .padding(.vertical, 6)
            }
        }
        .padding(.vertical, 4)
    }

    private var saving: Bool { store.queue.contains { $0.type == "correct_feedback" && $0.feedbackId == item.id } }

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

struct CorrectSheet: View {
    @EnvironmentObject private var store: ScoutStore
    @Environment(\.dismiss) private var dismiss
    let item: FeedbackItem
    @State private var decision: String
    @State private var reason: String

    init(item: FeedbackItem) {
        self.item = item
        _decision = State(initialValue: item.decision)
        _reason = State(initialValue: item.decision == "no" ? item.reason : "")
    }

    var body: some View {
        NavigationStack {
            Form {
                Text(item.title).font(ScoutTheme.title(18))
                Picker("Response", selection: $decision) {
                    Text("Save to buy").tag("yes")
                    Text("Good pick").tag("good")
                    Text("Not for me").tag("no")
                }
                .pickerStyle(.inline)
                if decision == "no" {
                    Section("Reason") {
                        TextField("Optional", text: $reason, axis: .vertical).font(ScoutTheme.body())
                    }
                }
            }
            .scoutDetail("Correct response")
            .toolbar {
                ToolbarItem(placement: .cancellationAction) { Button("Cancel") { dismiss() } }
                ToolbarItem(placement: .confirmationAction) {
                    Button("Save") {
                        store.correct(item, decision: decision, reason: reason.trimmingCharacters(in: .whitespacesAndNewlines))
                        dismiss()
                    }
                }
            }
        }
    }
}

/// A screen that lists part of `store.extras`, loading it first when needed.
struct ExtrasList<Content: View>: View {
    @EnvironmentObject private var store: ScoutStore
    let title: String
    @ViewBuilder let content: (Extras) -> Content

    var body: some View {
        List {
            if let extras = store.extras { content(extras) } else { ExtrasWaiting() }
        }
        .scoutDetail(title)
        .refreshable { await store.loadExtras() }
        .task { await store.loadExtras() }
    }
}

struct BrandsView: View {
    @EnvironmentObject private var store: ScoutStore

    var body: some View {
        ExtrasList(title: "Brands") { extras in
            ForEach(extras.brands, id: \.name) { brand in
                HStack {
                    VStack(alignment: .leading, spacing: 4) {
                        Text(brand.name).font(ScoutTheme.label(16)).foregroundStyle(brand.hidden ? ScoutTheme.muted : ScoutTheme.ink)
                        if brand.hidden {
                            Text("Hidden").font(ScoutTheme.body(13)).foregroundStyle(ScoutTheme.muted)
                        } else if let url = URL(string: brand.url), !brand.url.isEmpty {
                            Link("Shop", destination: url).font(ScoutTheme.body(13)).foregroundStyle(ScoutTheme.accent)
                        }
                    }
                    Spacer()
                    Button(brand.hidden ? "Show again" : "Never show") { store.setBrand(brand, hidden: !brand.hidden) }
                        .font(ScoutTheme.label(14))
                        .foregroundStyle(ScoutTheme.accent)
                        .frame(minHeight: 44)
                }
                .buttonStyle(.borderless)
            }
        }
    }
}

struct NotesView: View {
    @EnvironmentObject private var store: ScoutStore

    var body: some View {
        ExtrasList(title: "Your updates") { extras in
            if extras.notes.isEmpty { Text("No updates yet.").font(ScoutTheme.body()).foregroundStyle(ScoutTheme.muted) }
            ForEach(extras.notes) { note in
                VStack(alignment: .leading, spacing: 4) {
                    Text(note.body).font(ScoutTheme.label())
                    Text(note.when).font(ScoutTheme.body(12)).foregroundStyle(ScoutTheme.muted)
                    if !note.meaning.isEmpty { Text(note.meaning).font(ScoutTheme.body(13)).foregroundStyle(ScoutTheme.muted) }
                    Button("Undo") { store.deleteNote(note) }
                        .font(ScoutTheme.label(14)).foregroundStyle(ScoutTheme.accent).buttonStyle(.borderless)
                        .frame(minHeight: 36)
                }
            }
        }
    }
}

struct ScoresView: View {
    var body: some View {
        ExtrasList(title: "Preference scores") { extras in
            Section("Leaning towards") { rows(extras.scores.filter { $0.change >= 0.2 }) }
            Section("Cooled for now") { rows(extras.scores.filter { $0.change <= -0.2 }.reversed()) }
            Section("Neutral") { rows(extras.scores.filter { abs($0.change) < 0.2 }) }
        }
    }

    @ViewBuilder private func rows(_ scores: [ScoreChange]) -> some View {
        if scores.isEmpty { Text("Nothing yet").font(ScoutTheme.body()).foregroundStyle(ScoutTheme.muted) }
        ForEach(scores, id: \.self) { score in
            LabeledContent(score.tag, value: String(format: "%.1f", score.change)).font(ScoutTheme.body())
        }
    }
}

struct WardrobeView: View {
    var body: some View {
        ExtrasList(title: "Wardrobe history") { extras in
            if !extras.wardrobe.summary.isEmpty { Text(extras.wardrobe.summary).font(ScoutTheme.body()) }
            ForEach(extras.wardrobe.details, id: \.self) { TextRowView(row: $0) }
            Section("\(extras.wardrobe.items.count) items from your order history") {
                ForEach(Array(extras.wardrobe.items.enumerated()), id: \.offset) { TextRowView(row: $0.element) }
            }
        }
    }
}

struct TextRowView: View {
    let row: TextRow

    var body: some View {
        VStack(alignment: .leading, spacing: 2) {
            Text(row.title).font(ScoutTheme.label()).foregroundStyle(ScoutTheme.ink)
            Text(row.text).font(ScoutTheme.body(13)).foregroundStyle(ScoutTheme.muted)
        }
    }
}

struct ErrorsView: View {
    @EnvironmentObject private var store: ScoutStore

    var body: some View {
        ExtrasList(title: "Recent errors") { extras in
            Text(extras.weekly).font(ScoutTheme.body(13)).foregroundStyle(ScoutTheme.muted)
            if extras.errors.isEmpty {
                Text("No errors to look at.").font(ScoutTheme.body())
            } else {
                Button("Clear") { store.run("clear_errors") }
                    .font(ScoutTheme.label(14))
                    .foregroundStyle(ScoutTheme.accent)
                    .disabled(store.isWaiting("clear_errors"))
            }
            ForEach(Array(extras.errors.enumerated()), id: \.offset) { _, entry in
                VStack(alignment: .leading, spacing: 4) {
                    Text(entry.title).font(ScoutTheme.label(14))
                    Text(entry.detail).font(ScoutTheme.body(13)).foregroundStyle(ScoutTheme.muted)
                    if !entry.trace.isEmpty {
                        DisclosureGroup("Details") {
                            Text(entry.trace).font(.system(size: 11, design: .monospaced)).foregroundStyle(ScoutTheme.muted)
                        }
                        .font(ScoutTheme.body(13))
                    }
                }
                .textSelection(.enabled)
            }
        }
        .onAppear { store.markErrorsSeen() }
    }
}
