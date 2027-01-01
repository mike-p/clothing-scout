# Clothing scout

A private personal shopper for clothes. It learns your style, looks across shops for things you might want to buy, and keeps an eye on prices once you've saved something.

## What it does

- **Finds clothes for you.** Press **Get suggestions** and it searches in the background. A badge on the Suggestions tab shows when a new batch is ready.
- **Looks widely.** It checks the brands and shops you follow, including multi-brand stockists, and keeps discovering new labels. Each batch mixes familiar favourites with unfamiliar brands and a couple of more daring picks.
- **Learns from your answers.** Every item has three options:
  - **Save to buy** adds it to your Shortlist and is the strongest sign you like it.
  - **Good pick** says the scout was on track, even though you won't buy it.
  - **Not for me** turns it down, with an optional reason. Without one, it marks down the item's traits a little but leaves the ones you like as they are. When you give a reason, Claude looks at the product photo as well as the description.
- **Shows what it learned.** The Feedback page lists your responses from the last 30 days, 20 to a page, with the scores each one changed. Older ones are kept and can be shown from the last page. You can correct or undo any of them.
- **Suggests tweaks.** After every few responses, Claude reviews your feedback for mistakes and patterns. A badge on the Feedback tab shows when there are tweaks to apply or dismiss.
- **Forgives old opinions.** Preferences fade over time, so a brand you turned down can come back months later. You can still hide a brand for good on the Profile page.
- **Watches your Shortlist.** Saved items are checked for further price drops. A badge on the Shortlist tab shows when something has got cheaper since you saved it.
- **Emails you about price drops.** Add your address on the Shortlist page. You only get an email when something has come down.
- **Checks your size.** Where a shop publishes stock by size, items sold out in your size are left out. If the size can't be confirmed, the item still appears. Shortlist items show when stock was last checked.
- **Keeps to sensible prices.** By default nothing over £200, or £300 for jackets and coats, and dearer items rank lower. Change the limits on the Profile page.
- **Uses your order history.** Brands, garments and colours you've kept score a little higher, and ones you often return score lower.
- **Shows sales.** The Sales page picks 20 reduced items a day that fit your style, with the same three options, and says how many match in all. The set gets shorter as you answer, and you can ask for more sooner.
- **Takes plain-English updates.** Type changes on the Profile page, such as a new size, a different price limit or a shop to try. Each update can be undone.

Every item links to the shop's own page, where you buy it.

## How it works

- Claude reads your profile, notes and feedback, chooses suggestions, and searches the web for new products and shops.
- Product details and prices come from the shops' own websites.
- A weekly check refreshes shop listings and Shortlist prices. Asking for suggestions also refreshes shops that haven't been checked for a few days.
- Without Claude, the scout still reads shops and ranks items using your saved preferences.

## How the code fits together

The website is plain PHP with a SQLite database and no framework. The iPhone app is SwiftUI and talks to the same site.

| Part | Where |
| --- | --- |
| Website pages | `index.php`, `includes/view.php`, `assets/` |
| App requests (`?api=...`) | `includes/api.php` |
| What you can do, shared by the website and app | `includes/actions.php` |
| Reading shops and listings | `includes/http.php`, `catalog.php`, `listing.php`, `shops.php` |
| Finding new brands and other shops | `includes/discover.php`, `stockists.php` |
| Choosing suggestions and sales | `includes/suggestions.php`, `sales.php` |
| Learning your taste | `includes/preferences.php`, `feedback.php`, `notes.php`, `history.php`, `sizes.php`, `prices.php` |
| Claude calls and usage limits | `includes/claude.php` |
| Background searches and reviews | `includes/jobs.php`, `job-worker.php` |
| Weekly check and price emails | `cron.php`, `includes/watch.php`, `alerts.php` |
| Database tables | `db_migrate` in `includes/db.php` |
| iPhone app | `ios/ClothingScout/` (the site address is in `APIClient.swift`) |
| Look and feel | [DESIGN.md](DESIGN.md) |

A search gathers items from shops, drops what does not suit, scores the rest in code, then asks Claude to choose from a shortlist of up to 40 and to search the web. It runs in a separate process where the host allows it.

The app saves each answer on the phone first and sends it when it can.

## Running it locally

```bash
docker compose up --build
```

Open [http://localhost:8080](http://localhost:8080). The login password is in `data/.local-login`. Your local `config.php` and `data/scout.sqlite` are used, so Docker and a plain PHP server share the same local data.

Without Docker:

```bash
php scripts/init-config.php
php -S localhost:8080 router.php
```

Add your Claude key to `config.php` as `anthropic_api_key`.

Run `php scripts/check.php` to check the core rules. It uses a throwaway database and doesn't call Claude. Deploying runs these checks first. They also load every website page from test data.

## Trying a change

Keep the main folder for approved work, because a deploy uploads everything in it. Try each change in its own copy:

1. `python3 scripts/trial.py new NAME` copies the folder to `../clothing-scout-trials/NAME/work` and starts it at http://localhost:8081 (use `--port` if another trial has that one). The copy has Claude off and cannot be deployed.
2. Make the change in the copy. `python3 scripts/trial.py diff NAME` shows it.
3. Once approved, `python3 scripts/trial.py apply NAME` brings it into the main folder. If the same lines have changed there, nothing is applied.
4. `python3 scripts/trial.py remove NAME` deletes the copy.

Only one person or thread deploys at a time.

## When something fails

Crashes, failed searches, Claude and email failures, and warnings are saved in `data/errors.log`, wherever they happen: a web page, a request from the phone app, a background search or the weekly check. Each entry shows what was asked for and the path through the code. Passwords, tokens and form contents are left out.

The latest 50 are under **Recent errors** at the bottom of the Feedback page, along with when the weekly check last ran. **Clear** empties the list, while the entries stay in the file. Times are shown in UK time. Every page shows a notice if something has failed since you last looked, or if the weekly check is overdue. The file is kept to about 2 MB.

The Shops page shows which shops could not be read, and when the scout will try again. H&M, Uniqlo, New Balance and Buzz Rickson's are never visited, because their own sites cannot be read. The scout looks for those brands at multi-brand shops instead. The list is `SHOPS_NOT_READ` in `includes/stockists.php`.

## Claude usage limit

Claude disconnects itself after 40 requests in an hour, or 120 requests, 45 web searches or 1.5 million tokens in 24 hours. Run `python3 scripts/reconnect-claude.py` to reconnect the live site.

## What it stores

`data/scout.sqlite` keeps your profile, notes, feedback, purchase history, products and price history. Deploys never replace that file or `config.php`.

## Hosting on IONOS

The live app is at [https://mike-p.co.uk/clothing-scout/](https://mike-p.co.uk/clothing-scout/).

The iPhone app uses the same site. It signs in with your scout password, then unlocks with Face ID. It has the same pages and actions as the website: Shops has its own tab, and Feedback, Brands, updates, preference scores, wardrobe history and recent errors open from Profile. It keeps the last copy of each page, and sends saved answers when the phone is back online. Open `ios/ClothingScout.xcodeproj` in Xcode to install it. Xcode is required.

1. Copy `.deploy.env.example` to `.deploy.env` and set `SFTP_REMOTE_PATH` to the scout's own folder. The login is read from `../Mikes-Website/.deploy.env` if that exists; if not, fill it in here too. The script needs Python's `paramiko` (`pip3 install paramiko`).
2. Upload with `python3 scripts/deploy-sftp.py`. It runs the checks, saves a copy of the live database in `data/` (which git ignores), uploads only what changed, and puts the old version back if the site stops loading. Add `--dry-run` to see which lines would change. Each step is timed. After a good deploy it keeps the newest 5 database backups, plus the last one from each of the past 7 days, and removes the rest.
3. Put `config.php` on the server once.
4. A weekly cron calls `/clothing-scout/cron.php` on Mondays at 06:15.

The cron token is in `config.php`. A subdomain such as `scout.mike-p.co.uk` can be pointed at the same folder later.
