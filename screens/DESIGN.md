---
name: "Clothing Scout"
description: "Quiet wardrobe notebook design system: warm paper surfaces, dark ink typography, deep forest green primary actions, and brick red sale signals, adapted for a native-feeling iPhone personal shopper app."
---

## Overview

Clothing Scout is a private personal shopper that feels like a quiet wardrobe notebook—unhurried, tactile, and focused on the garment itself. Rather than noisy retail grids or generic iOS system blue, the interface pairs warm paper surfaces with dark ink, deep forest green for decisive actions, and brick red exclusively for sales and price drops.

On iPhone, native ergonomics lead: generous thumb-friendly targets, crisp iOS-style segmented/sheet affordances, swipeable review gestures (swipe right to Save to buy, swipe left to Not for me), and a persistent bottom tab bar across Suggestions, Sales, Shortlist, Feedback, and Profile.

## Colors

The palette preserves the exact Clothing Scout tokens across warm paper surfaces and high-contrast ink. Deep green (`accent`) anchors primary actions and price-drop links; brick red (`sale`) is reserved strictly for sale badges, fresh price drops, and count badges.

- **Background (`bg`):** `#f6f1ea` — warm paper page canvas.
- **Card (`card`):** `#fffdf9` — elevated cream-white garment cards, sheets, and sticky headers/tab bars.
- **Ink (`ink`):** `#1d1b18` — primary body text, item titles, and active navigation.
- **Muted (`muted`):** `#5d574e` — brand names, secondary metadata, and inactive navigation.
- **Line (`line`):** `#ddd4c8` — hairline 1px dividers and card/button outlines.
- **Accent (`accent`):** `#2c4036` — primary "Save to buy" button, shop links, and search-running indicator.
- **Sale (`sale`):** `#8a3b2a` — sale badges, fresh price drops, and notification count badges.
- **Semantic states:** `flash` (`#eef4ef`), `notice` (`#f6e7d8`), `unclear-feedback` (`#fbf1e6`), `score-up` (`#eef4ef`), `score-down` (`#f6e7e2`), and `missing-photo` (`#eee7dc`).

```yaml
colors:
  bg: "#f6f1ea"
  on-bg: "#1d1b18"
  card: "#fffdf9"
  on-card: "#1d1b18"
  ink: "#1d1b18"
  muted: "#5d574e"
  line: "#ddd4c8"
  accent: "#2c4036"
  on-accent: "#FFFFFF"
  sale: "#8a3b2a"
  on-sale: "#FFFFFF"
  flash: "#eef4ef"
  on-flash: "#2c4036"
  notice: "#f6e7d8"
  on-notice: "#1d1b18"
  unclear-feedback: "#fbf1e6"
  score-up: "#eef4ef"
  on-score-up: "#2c4036"
  score-down: "#f6e7e2"
  on-score-down: "#8a3b2a"
  missing-photo: "#eee7dc"
```

## Typography

To bring the website's quiet editorial warmth into the native iPhone app while keeping every price, brand, and action scannable at arm's length, **Gelasio** (a warm transitional serif closest on Google Fonts to Iowan Old Style) is used for item titles, page headers, and style summaries. **PT Sans** handles UI controls, prices, scout reasons, and native iOS tab/navigation labels with crisp legibility. **Spline Sans Mono** is available for tabular price comparisons and subtle metadata.

```yaml
typography:
  display-lg:
    fontFamily: "Gelasio"
    fontSize: 34px
    fontWeight: 700
    lineHeight: 40px
    letterSpacing: -0.4px
  display-lg-mobile:
    fontFamily: "Gelasio"
    fontSize: 28px
    fontWeight: 700
    lineHeight: 34px
    letterSpacing: -0.3px
  headline-lg:
    fontFamily: "Gelasio"
    fontSize: 22px
    fontWeight: 600
    lineHeight: 28px
    letterSpacing: -0.2px
  headline-md:
    fontFamily: "Gelasio"
    fontSize: 18px
    fontWeight: 600
    lineHeight: 24px
    letterSpacing: -0.1px
  title-sm:
    fontFamily: "PT Sans"
    fontSize: 16px
    fontWeight: 700
    lineHeight: 22px
    letterSpacing: 0px
  body-md:
    fontFamily: "PT Sans"
    fontSize: 15px
    fontWeight: 400
    lineHeight: 22px
    letterSpacing: 0px
  body-sm:
    fontFamily: "PT Sans"
    fontSize: 13px
    fontWeight: 400
    lineHeight: 18px
    letterSpacing: 0.1px
  label-lg:
    fontFamily: "PT Sans"
    fontSize: 15px
    fontWeight: 700
    lineHeight: 20px
    letterSpacing: 0.1px
  label-sm:
    fontFamily: "PT Sans"
    fontSize: 12px
    fontWeight: 700
    lineHeight: 16px
    letterSpacing: 0.4px
  mono-sm:
    fontFamily: "Spline Sans Mono"
    fontSize: 13px
    fontWeight: 500
    lineHeight: 18px
    letterSpacing: 0px
```

## Layout & Spacing

The iPhone app uses a single-column **Fluid Grid** inside a 390px mobile frame with 16px horizontal page margins and a strict 4px/8px spacing rhythm. Garment photography is the hero: each suggestion card gives the photo a tall, uncrowded 4:5 portrait frame, followed by clean vertical stacking with generous 16px–20px internal padding and 20px–24px breathing room between cards.

```yaml
spacing:
  gutter-xs: 4px
  gutter-sm: 8px
  gutter-md: 12px
  gutter-lg: 16px
  gutter-xl: 20px
  section: 24px
  page-margin: 16px
```

## Website item cards (Suggestions, Sales, Shortlist)

Taken from the Stitch screen `suggestions-editorial-list/SuggestionsEditorialList.html`. These pages are one column, at most 840px wide. Each card lies on its side: a 190px photo on white with the Sale and New idea pills over its top corner, then the shop name with **View in shop ↗** beside it and the price at the right, the title, the scout's reason, and a hairline above the answers. **Save to buy** is the filled pill; **Good pick** and **Not for me** are quiet buttons with thumb-up and thumb-down icons. "Why not?" opens as one line with **Send**. At 700px and narrower the photo goes on top, Save to buy spans the card and the other two sit side by side below it.

**Hover:** filled buttons darken to `#1d2b24`, outlined buttons take an ink border, quiet buttons gain a paper background and **View in shop** is underlined. Disabled buttons do not change.

On Suggestions, the title panel has an underlined **Give the scout feedback** link under its line of text. It goes to the note box below the cards and puts the cursor in it.

## Website header and Feedback

The header shows the 32px app icon beside **Clothing scout**; the same icon is the favicon (`assets/favicon.ico`, `assets/icon.png`) and the home-screen icon (`assets/apple-touch-icon.png`). On Feedback, **Recent errors** has a small outlined **Clear** button above the list, shown only when there are errors.

The site keeps its own serif type and app icon in place of the mock's web fonts and hanger mark. The iPhone app keeps its layout and uses the matching SF Symbols (`hand.thumbsup`, `hand.thumbsdown`, `arrow.up.right`).

## Elevation & Depth

Depth is conveyed through **low-contrast warm outlines** (`1px solid #ddd4c8`) and subtle tonal separation between the `#f6f1ea` paper canvas and `#fffdf9` cards—never heavy drop shadows. Sticky top navigation bars and the bottom iOS tab bar use solid `#fffdf9` surfaces with a crisp `#ddd4c8` hairline divider, avoiding glassmorphic blur so the paper aesthetic stays tactile and grounded.

## Shapes

Cards and panels use a generous `16px` radius to feel like rounded index cards in a notebook. Form inputs and inline reason fields use `10px`. All primary, secondary, and shop-link buttons, as well as status pills, use full pill (`9999px`) radii.

```yaml
rounded:
  sm: 6px
  DEFAULT: 10px
  md: 12px
  lg: 16px
  xl: 20px
  full: 9999px
```

## Motion & Micro-interaction

Interactions feel immediate and tactile, like turning a page or filing a card. Button taps and swipe-decision thresholds respond in 100ms, while inline reason drawers ("Not for me") and confirmation sheets ease open smoothly over 220ms. Nothing bounces or loops decoratively.

```yaml
motion:
  state-change:
    duration: 100ms
    delay: 0ms
    timingFunction: ease-out
  surface-enter:
    duration: 220ms
    delay: 0ms
    timingFunction: cubic-bezier(0.2, 0, 0, 1)
  surface-exit:
    duration: 150ms
    delay: 0ms
    timingFunction: cubic-bezier(0.3, 0, 1, 1)
```

## Voice & Content Strategy

- **Tone of voice:** Quiet, observant, and personal—like a trusted stylist's margin note. No hype ("Steal of the century!", "Elevate your wardrobe").
- **Capitalisation:** Sentence case across all headings, tabs, buttons, and scout reasons. Brand names retain their own casing or subtle uppercase tracking.
- **Terminology:** Always use *Suggestions*, *Sales*, *Shortlist*, *Feedback*, *Profile*; actions are *Save to buy*, *Good pick*, *Not for me*.
- **Numbers & currency:** Prices default to pounds (`£`) with `tabular-nums`, showing struck-through previous prices beside sale prices.
- **Empty states:** Plain, calm sentences without decorative illustrations ("Nothing on your shortlist yet.").

## Components

Component implementations live as individual HTML sticker sheet files in
`components/`. Each file contains the canonical, styled HTML components with
`<!-- COMPONENT: name -->` comment markers. Read each file before use.

- **Badge** → `@components/badge.html` — `badge-numeric`, `badge-dot`
- **Button** → `@components/button.html` — `button-primary`, `button-icon`, `button-with-icon`
- **Card** → `@components/card.html` — `card-elevated`, `card-action`, `card-interactive`, `card-interactive-2`
- **Input Field** → `@components/input-field.html` — `input-field-text`, `input-field-icon`
- **Tabs** → `@components/tabs.html` — `tabs-horizontal`, `tabs-with-icon`
