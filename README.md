# Clothing scout

Private style helper. It learns from a written brief, pasted product links, and yes/no reasons, then looks for places to buy a piece, similar items, and sales.

## Local

```bash
php scripts/init-config.php
php -S localhost:8080 router.php
```

Open [http://localhost:8080](http://localhost:8080). The generated password is in `data/.local-login`.

Add your Claude key to `config.php` as `anthropic_api_key`. Claude interprets your brief and no reasons, searches the web for products, and picks suggestions. Without a key, the scout still reads shops and ranks with the saved profile.

Claude disconnects itself after 40 requests in an hour, or 120 requests, 45 web searches or 1.5 million tokens in 24 hours. Run `python3 scripts/reconnect-claude.py` to reconnect the live site.

## What it stores

`data/scout.sqlite` keeps the brief, pasted links, feedback, products, and price history. Deploys do not replace that file.

## IONOS

The live app is at [https://mike-p.co.uk/clothing-scout/](https://mike-p.co.uk/clothing-scout/).

1. Copy `.deploy.env.example` to `.deploy.env` and fill in the SFTP login.
2. Upload with `python3 scripts/deploy-sftp.py`.
3. Put `config.php` on the server once. Later deploys skip it and leave the database alone.
4. A weekly cron calls `/clothing-scout/cron.php` on Mondays at 06:15.

The cron token is in `config.php`. Each run checks a small batch of shops so it stays inside the host time limit. A subdomain such as `scout.mike-p.co.uk` can be pointed at the same folder later.
