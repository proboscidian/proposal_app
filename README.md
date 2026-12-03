# IWW Proposals

An AI-assisted proposal builder (PandaDoc-style) written in plain PHP 8.2 + SQLite.

## Features

- Multiple LLM providers via API key (Anthropic, OpenAI, Gemini, or any OpenAI-compatible endpoint such as Fireworks / Kimi); per-request model picker in the editor
- Website URL analysis -> editable Challenge and Our Solution sections, with automatic desktop/mobile screenshots
- Multi-page Solutions section, drag-and-drop section reordering
- AI-generated Table of Contents and Executive Summary
- Reusable library of text blocks and images (searchable by title/keyword)
- Clients (CSV import), users (admin/creator roles), products/services catalog
- Pricing with editable quantities, optional items, and client-selectable live totals
- Merge variables (`{{client_name}}`, `{{total_once}}`, ...), client logos, proposal templates, one-click duplication
- Send by SMTP with an editable cover letter; creator is notified when the proposal is opened or signed
- PDF download (headless Chrome), slide deck (online presentation + .pptx download)
- Post-signature payment link and webhook

## Requirements

- PHP 8.2+ with `pdo_sqlite`, `curl`, `mbstring`, `dom`, `zip`, `gd` (for PPTX)
- [Composer](https://getcomposer.org/)
- Headless Chrome / Chromium at `/usr/bin/google-chrome` (screenshots + PDF). Change `CHROME_BIN` in `_scraper.php` and `CHROME` in `pdf.php` if installed elsewhere
- Apache (`.htaccess` files are included) or equivalent rules blocking `data/` and `_*.php`

## Install

```bash
git clone https://github.com/proboscidian/proposal_app.git proposals
cd proposals
composer install --no-dev
chmod -R 775 data        # web server user must be able to write here
```

Set the public URL (defaults are for the IWW dev server) and, optionally, the first admin account:

```bash
export IWW_SITE_URL="https://your-domain.com"
export IWW_ADMIN_EMAIL="you@your-domain.com"
export IWW_ADMIN_PASSWORD="choose-a-strong-one"
```

If `IWW_ADMIN_PASSWORD` is not set, a random password is generated on first run and written to
`data/INITIAL_ADMIN_PASSWORD.txt` — log in, then delete that file.

Note: `UPLOADS_URL` in `_db.php` assumes the app lives at `/proposals/`; adjust it if you deploy elsewhere.

Open `/proposals/admin/` and sign in. Then, as admin, go to **Settings** to add:

1. An LLM provider and API key (use the Test button)
2. SMTP credentials (for sending proposals and notifications)
3. Agency name, contact details, and logo

## Layout

| Path | Purpose |
|---|---|
| `admin/` | Authenticated app: proposals, editor, clients, library, catalog, users, settings, AI + API endpoints |
| `view.php`, `sign.php`, `confirm.php`, `track.php` | Public client-facing proposal, e-signature, and open tracking |
| `pdf.php`, `deck.php`, `deck_pptx.php` | PDF export, online slide deck, PowerPoint export |
| `_db.php` | Schema + safe additive migrations (SQLite) |
| `_llm.php`, `_scraper.php`, `_mailer.php`, `_render.php` | LLM adapters, site analysis, SMTP, merge variables/cloning |
| `data/` | Runtime only (database, uploads, caches) — never committed |

## Security notes

- `data/proposals.db` stores API keys and SMTP credentials in plain text; keep `data/` out of version control and web access (the included `.htaccess` denies it).
- Back up `data/` regularly.
