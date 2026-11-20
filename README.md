# DokuWiki noagent plugin

Redirect visitors to designated wiki pages or external URLs based on their `User-Agent` and preferred language — for example, sending legacy browsers, embedded webviews, or specific user agents such as Vivaldi to a notice page asking them to switch browsers.

## Features

* **Rule-based User-Agent matching**: define one or more regular-expression rules, each pointing to a DokuWiki page (with optional `#section` fragment) or an `http(s)://` URL.
* **Language-aware redirects**:
  * **Automatic [Translation plugin](https://www.dokuwiki.org/plugin:translation) integration** (on by default): resolves internal target pages to the visitor's browser language (`getBrowserLang()`, falling back to the current page's language namespace), falls back to the base target page when a translation does not exist yet, and allows using the language switcher on the target page without redirect loops.
  * **Per-rule `lang:` filters**: match visitors' `Accept-Language` header (with RFC quality weights and BCP 47 prefix matching) even without the Translation plugin installed.
* **Loop & lockout protection**: visitors already on the target page (or another translation of it) are never redirected; logged-in administrators are never locked out of `?do=admin`; additional pages/namespaces can be exempted via `exclude_pages`.
* **Built for current DokuWiki**: targets PHP 8.2+ and modern DokuWiki extension APIs.

## Installation

Install from URL in the Extension Manager:

`https://github.com/tracyhatemice/dokuwiki-plugin-noagent/zipball/main`

## Configuration

All settings are in the Configuration Manager under *Noagent*:

| Setting           | Default | Meaning |
|-------------------|---------|---------|
| `rules`           | *(empty)* | Multi-line list of redirect rules (one per line, evaluated top to bottom). Blank lines and lines starting with `#` are ignored. |
| `use_translation` | on      | When the Translation plugin is installed, automatically translate internal targets for rules without an explicit `lang:` filter. |
| `exclude_pages`   | *(empty)* | Case-insensitive regex (without delimiters, matched against `:page:id` like `hidepages`) for pages that should never trigger a redirect. |
| `skip_admin`      | off     | Skip redirects for logged-in administrators (and allow `?do=login` so administrators can sign in). Logged-in administrators can always reach `?do=admin` regardless of this setting. |

### Rule syntax

```text
<ua-regex> <target>
lang:<code1,code2,...> <ua-regex> <target>
```

* **`<ua-regex>`**: case-insensitive Unicode regular expression without delimiters (`/.../ui`), matching DokuWiki's own regex settings. Escape literal `/` as `\/`.
* **`<target>`**: a DokuWiki page ID (e.g., `unsupported`, `wiki:vivaldi_notice`, `unsupported#browser`) or an external `http://` / `https://` URL.
* **`lang:<codes>`** *(optional)*: comma-separated BCP 47 language tags matched against `Accept-Language` (falling back to the current page's Translation namespace if `Accept-Language` is absent). A base tag like `lang:zh` matches `zh`, `zh-CN`, `zh-TW`, etc.; a specific tag like `lang:zh-tw` matches `zh-TW` and takes precedence over `lang:zh` at equal quality. Among consecutive `lang:` rules whose User-Agent pattern matches, the highest-priority visitor language wins.

### Example rules

```text
# Send embedded webview users to language-specific pages (works with or without Translation plugin)
lang:zh-tw,zh-hk InAppBrowser zh-tw:unsupported
lang:zh InAppBrowser zh:unsupported
InAppBrowser unsupported

# Send Vivaldi users to a dedicated notice page
Vivaldi wiki:vivaldi_notice

# Send legacy IE users to an external browser guide
MSIE|Trident\/7\.0 https://browsehappy.com/
```

If you have the **Translation** plugin installed and leave `use_translation` enabled, a single rule such as `Vivaldi unsupported` automatically redirects visitors to their matching translation (e.g., `zh:unsupported`, `ja:unsupported`) and falls back to `unsupported` if no translation exists.

## Development

Everything runs in Docker; PHP is not needed on the host. The DokuWiki checkout (default `../../dokuwiki`, override with `DOKUWIKI_PATH`) and the [dev plugin](https://www.dokuwiki.org/plugin:dev) (default `../dokuwiki-plugin-dev`, override with `DEV_PLUGIN_PATH`) are mounted read-only and copied into the containers, so nothing is written to them. The checkout needs its test dependencies (`_test/vendor`) installed.

```bash
docker compose run --rm test                  # unit tests; arguments go to phpunit, e.g. --filter RuleMatcher
docker compose run --rm dev check             # code style & static checks (dev plugin); also: fix, ...
docker compose up -d wiki                     # dev wiki on http://127.0.0.1:8405/ (admin/admin)
docker compose run --rm smoke                 # HTTP 302 redirect checks against the dev wiki
docker compose down -v                        # remove containers and the wiki volume
```

Run as `UID=$(id -u) GID=$(id -g) docker compose …` if your user is not 1000:1000.
