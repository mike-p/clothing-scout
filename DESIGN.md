# Clothing scout design system

This is the current look of the website and the iPhone app. Use it as the starting point for design work. The website styles live in `assets/app.css`. The app uses the same palette and fonts, set in `ios/ClothingScout/Theme.swift`.

## Shared idea

Clothing scout is a private personal shopper. The interface should feel like a quiet wardrobe notebook: warm paper, dark ink, and one deep green for the main action. Sale and price-drop notices use a brick red. The product photo is the main thing on each item.

The same decisions appear on both:

- **Save to buy** puts the item on the Shortlist.
- **Good pick** says the suggestion was right, without saving it.
- **Not for me** turns it down, with an optional reason.

## Colour

| Token | Value | Use |
| --- | --- | --- |
| `--bg` | `#f6f1ea` | Page background |
| `--ink` | `#1d1b18` | Main text |
| `--muted` | `#5d574e` | Secondary text, inactive navigation |
| `--card` | `#fffdf9` | Cards, panels, header |
| `--line` | `#ddd4c8` | Borders and dividers |
| `--accent` | `#2c4036` | Primary buttons, links, price drops |
| `--sale` | `#8a3b2a` | Sale badge, fresh price drop, count badges |
| Flash | `#eef4ef` | Success message |
| Notice | `#f6e7d8` | Warning message |
| Unclear feedback | `#fbf1e6` | Feedback row that needs a clearer reason |
| Score up | `#eef4ef` on `--accent` | Preference went up |
| Score down | `#f6e7e2` on `--sale` | Preference went down |
| Missing photo | `#eee7dc` | Placeholder when a shop has no image |

The iPhone app uses the same colours.

## Type

Website:

- Family: Iowan Old Style, then Palatino, then serif
- Body: 16px, line height 1.5
- Card title: 18px
- Style summary: 18px
- Badge and table heading: 12px to 14px
- Brand name: bold, slight letter spacing

iPhone app:

- Gelasio for titles and item names
- PT Sans for everything else

## Space and shape

- Page width: up to 1080px, with 16px side margin
- Card and panel radius: 16px
- Input radius: 10px
- Button radius: pill
- Card grid: as many columns as fit, minimum 230px, 16px gap
- Card photo: a 4:5 frame on white, shown whole
- Panel padding: 20px, 16px on a narrow screen
- Main page padding: 28px top, 64px bottom

The app uses the same 16px card and photo frame.

## Website components

**Header.** Sticky cream bar. Brand on the left. Navigation on a computer: Suggestions, Sales, Shortlist, Shops, Feedback, Profile. The current page is ink; the others are muted. A red count badge marks new suggestions, price drops, tweaks (on Feedback) or errors (on Profile). Profile has sub tabs: Your profile, Brands, Your updates, Preference scores, Wardrobe history, Recent errors. Log out is at the foot of Your profile. A green dot means a search is running.

**Item card.** Photo, brand line, sale or new-idea badge, title, price, struck-through previous price, price-drop note, scout reason, other sale colours, then a shop link. Save to buy is the full-width green button. Good pick and Not for me sit side by side as outlined buttons. Not for me opens an optional reason field and a Send button.

**Answering a card.** The buttons give way to a short confirmation, green or brick red. The card slides right for a yes and left for a no or a removal, then the others move up. With reduced motion, the slide is turned off.

**Suggestions.** A slim header with the title, how many are left and Get more. The note box sits below the cards.

**Buttons.** Primary is green with white text. Secondary is transparent with an ink outline. Shop link is an outlined green pill that fills green on hover.

**Forms.** Labels sit above fields. Fields are white with a warm border. Setup and profile use a single column, narrow on the login page.

**Shops.** Every shop the scout knows, grouped by how it is used: followed brands, followed multi-brand shops, brands found at other shops, new finds, coming up, could not be read, and hidden. Pills at the top jump to each group. Shops sit in a plain grid with a hairline above each: name, counts, then the last check.

**Feedback.** Suggested tweaks, then a table of answers from the last 30 days, 20 to a page, with learned changes. Newer and Older sit centred below the table, and a link on the last page shows anything older. On a narrow screen each row becomes a stacked block. A tweak is a bordered note with Apply or Keep for later, and Dismiss.

**Notices.** A green flash for a saved change. A warm notice when Claude is unavailable.

## iPhone app components

**Sign in and lock.** Title, one line of explanation, password field or Face ID button.

**Tabs.** Suggestions, Sales, Shortlist, Shops, Profile. Counts appear as system badges. Feedback opens from Profile, whose badge counts new tweaks and errors.

**Loading.** A search shows a green card with a spinner, and card outlines that fade gently when the list is empty. Other screens show a spinner and Loading, or Try again if they fail.

**Messages.** A dark bar above the tabs says what the last change did, then goes after five seconds.

**Item row.** Photo, brand, title, price, previous price, price drop, reason, other colours, shop link, then the same three buttons. Not for me opens an optional reason and Send.

**Swipes on Suggestions and Sales.** Keep the buttons. Swipe left to right to Save to buy. Swipe right to left to Not for me, which opens the optional reason. On Shortlist, swipe right to left to Remove.

**Sales and Shortlist.** Check shops now or Check prices now sits above the items. Shortlist items have Remove, and a row sets the price-drop email.

**Shops.** The website's groups, each shop opening in the browser.

**Feedback.** Suggested tweaks with Apply or Keep for later, and Dismiss. Below that, responses from the last 30 days, 20 at a time with a Show more button, then a button that includes anything older. Each shows the item, the decision, the reason, what the scout learned, the score changes, and Correct and Undo.

**Profile.** Links to Feedback, Brands, Your updates, Preference scores, Wardrobe history and Recent errors, then the update field, the brief, and Sign out.

**Offline.** A line at the top of a list when the phone is offline or still sending saved changes.

## Layout notes

- On a narrow screen the website copies the app: a bottom bar of Suggestions, Sales, Shortlist, Shops and Profile, with Feedback as a sub tab of Profile.
- Website item decisions stay on the card. The app can also use the swipes above.
- One item, one decision. After a decision the item leaves the list.
- Prices are in pounds unless a shop uses another currency.
- Empty lists say that nothing is there yet, without decoration.

## Where to change things

- Website colour, type, and spacing: `assets/app.css`
- Website page structure: `includes/view.php` and `index.php`
- iPhone screens: `RootView.swift`, `ShopsView.swift`, `ProfileView.swift` and `Loading.swift` in `ios/ClothingScout`
- This file: update it when the look changes, so the website and the app stay in step
