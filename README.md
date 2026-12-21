<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Website SEO, DNS, and Analytics Tools

Run `php artisan migrate` after deploying to add website integration settings, SEO fields, and website blog post, taxonomy, comment, and revision tables. If your deployment caches routes, run `php artisan route:cache` after deploying so the post endpoints are registered.

### Google Search Console and Analytics

Create a Google OAuth web application, enable the Google Search Console API, Google Analytics Admin API, and Google Analytics Data API, and register `{APP_URL}/api/oauth/google/search-console/callback` as an authorized redirect URI. Configure `APP_URL` to the Laravel API's public base URL, plus `GOOGLE_SEARCH_CONSOLE_CLIENT_ID`, `GOOGLE_SEARCH_CONSOLE_CLIENT_SECRET`, and `FRONTEND_URL`. Laravel derives the same callback URI from `APP_URL` for both authorization and token exchange, so do not configure a separate redirect URI. The callback URI must exactly match the Google Cloud client and use HTTPS in production. Run `php artisan config:clear` after changing `APP_URL`.

Website admins connect their Google account from that website’s Search Console or Analytics page, then select the matching Search Console property or GA4 web property. Google OAuth consent and test-user settings must allow the account being connected. The app requests read-only scopes.

### Cloudflare DNS

Set `CLOUDFLARE_API_TOKEN` on the Laravel server to the existing platform Cloudflare API token with **Zone:Read**, **Zone:Edit**, and **DNS:Edit** permissions. The server-side integration creates or retrieves zones and manages records only after a domain is delegated to Cloudflare; never expose this token to the frontend. In production, set `WEBSITE_SERVER_IP` to the Laravel production server's fixed public IPv4 address. Production does not derive this value from DNS: resolving a hostname that is itself being configured can make the displayed target IP change during propagation. If the explicit address is missing or not public, the API reports no server IP until it is configured. In local development only, Laravel can resolve `WEBSITE_PUBLIC_HOST` or the Laravel `APP_URL` host. Do not configure the frontend host as `WEBSITE_PUBLIC_HOST`.

The customer-facing multi-domain form uses Cloudflare nameserver delegation. Laravel creates or retrieves a Cloudflare zone and displays its assigned nameservers; the customer replaces the nameservers at their registrar. A scheduled check detects delegation, waits for the Cloudflare zone to become active, then creates the root and `www` A records for the configured website server. Those records are proxied through Cloudflare, and SSL becomes active only after valid certificates are observed for both hostnames. The customer does not add A records manually.

The multi-domain API retains its A-record method for compatibility, and the original single-domain nameserver flow remains supported. The Cloudflare DNS Editor continues to use the existing integration.

Nameserver delegation moves all DNS hosting for that domain to the Cloudflare zone. Existing MX/TXT and other service records are not automatically copied by this flow. Ensure required email and third-party DNS records exist in the Cloudflare zone before the customer switches nameservers.

DNS verification does not itself attach a hostname to a web application. Configure the production origin once to accept customer hostnames and route them to this Laravel application's `public` document root (for example, through a supported catch-all virtual host or equivalent). Preserve the original `Host` header so Laravel can resolve each verified hostname to its `website_id` and render the published page as HTML. This is a one-time platform-origin requirement, not a per-customer Hostinger website setup. Confirm that the chosen Hostinger plan supports this routing; a DNS change cannot create a virtual host. The Next.js renderer is not in this visitor request path.

Websites created from the CMS receive a temporary preview URL such as `http://my-site-123.app.globalstudygrants.com`. Set `WEBSITE_PREVIEW_HOST=app.globalstudygrants.com`, add a wildcard `*.app` A record to the same IP as the existing `app` A record, and configure the web server to accept `*.app.globalstudygrants.com` and route it to Laravel's `public/index.php`. The existing `app` A record alone does not cover these site-specific hosts. Laravel resolves each preview hostname to its website; the numeric suffix keeps names unique. The preview renders published pages only. The IP-based `/preview/{website_id}` route remains available as a fallback when no preview host is configured.

Cloudflare for SaaS Custom Hostnames have not been enabled in this integration. A read-only probe using the existing token could list zones, but `GET /zones/{zone_id}/custom_hostnames` returned HTTP 403 with Cloudflare error `10000` (`Authentication error`). The customer-facing flow therefore uses nameserver delegation, not CNAME/TXT Custom Hostnames.

After adding a validated domain, Laravel queues activation and TLS checks. Keep a queue worker running:

```sh
php artisan queue:work --tries=3 --timeout=30
```

Run Laravel's scheduler once per minute. It also publishes scheduled blog posts at their website-local publish time. On Linux, add this cron entry (replace the path with the Laravel project directory):

```cron
* * * * * cd /path/to/1vanta-api && php artisan schedule:run >> /dev/null 2>&1
```

On Windows, use Task Scheduler to run `php artisan schedule:run` from the Laravel project directory every minute. The existing database queue tables are created by the framework migrations.

### Sitemap and llms.txt

`/sitemap.xml` and `/llms.txt` are served by Laravel and generated dynamically for the incoming website host from its published pages and blog posts. Laravel also renders the customer-facing blog index at `/blog` and published articles at `/blog/{slug}`, including approved comments and a moderated comment form. These files update automatically when published content changes. Configure the web server or reverse proxy to send customer website requests to Laravel while preserving the original `Host` header.

### Google Gemini page generation and SEO checks

Page-draft and per-field generation use the hierarchical website/page context and Google Gemini. Website and page content is sent to Google when generating. SEO validation is separate, and generated drafts are not saved until an administrator reviews and saves them.

1. Create a Gemini API key in Google AI Studio and configure it on the Laravel server:

   ```dotenv
   GEMINI_API_KEY=your-server-side-api-key
   GEMINI_MODEL=gemini-3.5-flash-lite
   GEMINI_TIMEOUT=120
   ```

   The key is used only by Laravel and is never sent to the browser. Requests use the Gemini Interactions API with response storage disabled. Run `php artisan config:clear` and restart Laravel after changing environment values.

2. Run `php artisan migrate` to add primary and secondary keyword fields.

Users need page-update permission to generate drafts or request SEO reports. Drafts remain unsaved until the administrator reviews and saves them.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

In addition, [Laracasts](https://laracasts.com) contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

You can also watch bite-sized lessons with real-world projects on [Laravel Learn](https://laravel.com/learn), where you will be guided through building a Laravel application from scratch while learning PHP fundamentals.

## Agentic Development

Laravel's predictable structure and conventions make it ideal for AI coding agents like Claude Code, Cursor, and GitHub Copilot. Install [Laravel Boost](https://laravel.com/docs/ai) to supercharge your AI workflow:

```bash
composer require laravel/boost --dev

php artisan boost:install
```

Boost provides your agent 15+ tools and skills that help agents build Laravel applications while following best practices.

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
