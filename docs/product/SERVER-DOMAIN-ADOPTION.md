# Activating a domain that is already set up on the server

Use this when a domain has already been added to the site in Forge, has a certificate and points at this server, but
the normal custom-domain flow cannot finish because the DNS must stay as it is (typically `www` is an existing CNAME to
the root, so the unique verification CNAME will never appear).

It is **not** a second way for customers to verify a domain. "Points at our server" says nothing about who owns a name,
so only a Platform Owner with shell access can do this, with a reason, and it is written to the Platform Owner audit
trail. Nothing changes in DNS, Forge, or the website.

## What is checked

The business and website match and the website is published; no other website, business or agency holds the root or
`www` name, and it is not a platform hostname; the root and `www` resolve only to `FORGE_A_RECORD_IP` (no stray IPv6);
and both answer over verified TLS from this application (a one-time random file in `public/.well-known/`, removed
afterwards), with `www` permanently redirecting to the root.

## Commands

Run on the server as `forge`:

```bash
cd /home/forge/getmotiongrove.com/current
```

Dry run (writes nothing to the database):

```bash
php8.3 artisan website-domains:adopt example.com --business=BUSINESS_UID --website=WEBSITE_UID --actor=OWNER_EMAIL
```

Apply:

```bash
php8.3 artisan website-domains:adopt example.com --business=BUSINESS_UID --website=WEBSITE_UID --actor=OWNER_EMAIL --reason="Existing Forge domain with certificate; DNS unchanged" --apply --confirm=example.com
```

Check every page, file, form, the sitemap, robots.txt and the www redirect over public HTTPS (read only):

```bash
php8.3 artisan website-domains:check-live example.com
```

Roll back (without `--apply` it only says what it would do):

```bash
php8.3 artisan website-domains:adopt example.com --actor=OWNER_EMAIL --rollback --reason="Reverting adoption" --apply --confirm=example.com
```

## Notes

- If `check-live` reports robots.txt, the nginx configuration for that domain serves robots itself. Apply the robots
  rule from `FORGE-STAGING.md` section 4 to the domain's nginx configuration.
- An adopted domain is Active, which the background processor never changes. It holds no Forge id (any left by an earlier failed attempt are kept in the audit trail), so removing it in
  MotionGrove leaves the Forge domain and certificate in place.
- Certificate renewal stays with Forge.
