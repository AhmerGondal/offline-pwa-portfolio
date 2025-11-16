# Offline Drafting Kit (PWA) — Portfolio Repo

[![PWA](https://img.shields.io/badge/PWA-Ready-0f172a?logo=pwa&labelColor=38bdf8)](#)
[![Works Offline](https://img.shields.io/badge/Works_Offline-Yes-0f172a)](#)
[![Service Worker](https://img.shields.io/badge/Service_Worker-v13-0f172a)](#)
[![IndexedDB](https://img.shields.io/badge/IndexedDB-Backed-0f172a)](#)
[![Language](https://img.shields.io/badge/Stack-JS_+_PHP-0f172a)](#)

Set of production-grade offline utilities (queue, drafts APIs, HTML injection) with a demo UI and sanitized PHP endpoints.
Use this repository as a public-facing portfolio of your work.

> **Terminology**: any occurrence of the prefix **OGP** is a neutral alias for "*Offline Gauge Platform*" (an anonymized product label).

---

## What's inside

```
offline-pwa-portfolio/
├── README.md
├── webroot/
│   ├── sw.js
│   ├── index.html           # Demo page
│   └── assets/
│       ├── js/offline.js
│       └── css/demo.css
├── server/                  # Sanitized PHP endpoints
│   ├── entry.php
│   ├── ogp_RT.php
│   ├── ogp_Pumper (1).php
│   ├── ogp_submit_rt.php
│   ├── ogp_submit_wt.php    # stub added if source missing
│   ├── ogp_submit_pumper.php
│   ├── ogp_submit_entry.php
│   └── service_refreshGauges.php
├── docs/                    # Portfolio site
│   └── index.html
├── scripts/
│   ├── serve_php.sh         # quick dev server
│   └── serve_php.ps1
├── .editorconfig
├── .gitignore
├── COMPLIANCE-SANITIZATION.md
├── SECURITY.md
└── CHANGELOG.md
```

### Client runtime

- **`webroot/assets/js/offline.js`** registers the Service Worker, maintains a local buffer until the SW controls the page, forwards messages, and exposes a <code>window.OGPOffline</code> helper to queue POSTs and interact with the outbox. 
- **`webroot/sw.js`** implements outbox persistence in IndexedDB (with CacheStorage fallback), supports <code>/__sw/drafts</code>, <code>/__sw/wt_drafts</code>, and injects local RT/WT maps into target HTML pages. 

### Server endpoints

Endpoints under <code>server/</code> are sanitized. They are expected to accept <code>application/x-www-form-urlencoded</code> or JSON payloads. The SW adds <code>X-OGP-No-Redirect</code> and <code>X-Requested-With: fetch</code> headers and, when missing, appends <code>ogp_json=1</code> for known endpoints.

## Quick start

```bash
# 1) Run a local PHP dev server serving the webroot
php -S 127.0.0.1:8080 -t webroot

# 2) In a separate shell, serve PHP endpoints (if your PHP binaries differ, adjust the script)
php -S 127.0.0.1:8090 -t server

# Optional: edit webroot/index.html to point to /server/*.php
```

Open http://127.0.0.1:8080 and try the demo form. Toggle your browser offline, then click **Request flush** to see background sync in action.

## Anonymization policy

This portfolio replaces emails, IP addresses, hostnames/URLs, obvious credential variables (e.g., <code>$dbUser</code>, <code>$password</code>), and long token-like strings with placeholders such as <code>&lt;REDACTED_EMAIL&gt;</code>.
See **COMPLIANCE-SANITIZATION.md** for details and counts; please review before publishing.

## Deploying as a portfolio

- Keep <code>webroot/</code> as the document root so that <code>/sw.js</code> has scope <code>/</code> per the client code.
- Serve <code>server/</code> via PHP/Apache/Nginx+PHP-FPM or Docker.
- If you don't intend to expose server behavior, leave the stubs and scrub more aggressively.

## Credits

This work packages your provided Service Worker and client offline harness (v13) into a presentable, shareable repo while preserving behavior and removing potentially sensitive details.
