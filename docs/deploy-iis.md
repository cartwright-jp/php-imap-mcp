# Deploying on IIS (Windows)

> **Community-maintained.** IIS is not tested in CI, and the maintainer has no IIS server to try it on. This guide and [`contrib/iis/web.config`](../contrib/iis/web.config) are kept up to date by users who run the server on IIS. If something here does not work, please open an issue or a pull request. The main deployment guide is [deploy-xserver.md](deploy-xserver.md) (Apache, in Japanese).

How to run php-imap-mcp on a Windows host with IIS and PHP over FastCGI, and connect it from a claude.ai custom connector. Replace `example.com` and the paths with your own.

## 0. Things to know first

- Claude connects from Anthropic's servers, not from your computer, so the MCP endpoint must be reachable from the internet over HTTPS. Anthropic's source ranges are listed at <https://platform.claude.com/docs/en/api/ip-addresses>; `auth.allowed_ips` in `config.php` should hold them.
- claude.ai uses the MCP URL without the trailing slash (`https://example.com/mcp`). A redirect (301 to `/mcp/`, from `http://` to `https://`, or to or from `www`) makes the connector fail, because the `Authorization` header is dropped.
- The OAuth callback URL is `https://claude.ai/api/mcp/auth_callback`.
- Clients look for the authorization server metadata at the site root first (`/.well-known/oauth-authorization-server/mcp`). Section 4 makes the site root answer it.

## 1. What the host must provide

| Need | Why |
|---|---|
| PHP 8.1 or later over FastCGI, with `sodium`, `openssl`, `mbstring`, `iconv` and `json` | `bin/check-config.php` tells you if one is missing |
| The IIS URL Rewrite module | `web.config` sends every request to `index.php`. Without the module IIS answers 500 for the folder |
| `web.config` may set `httpErrors existingResponse="PassThrough"` | otherwise IIS can replace the 401 and its `WWW-Authenticate` header with its own error page, and the OAuth sign-in fails |
| Anonymous authentication for the folder, and the `Authorization` header reaching PHP as `HTTP_AUTHORIZATION` | the MCP endpoint reads the bearer token from it. IIS's FastCGI passes it by default; Basic or Windows authentication on the folder would get in the way |
| `REMOTE_ADDR` is the real client address | the IP allow-list and the login lockout use it. Behind a proxy or CDN it is the proxy's address |
| A folder outside the web root that the application pool's user can write | `runtime.storage_dir` (lockout state, used codes, refresh tokens) and the audit log. `config.php` and the code should live there too |
| Outbound IMAP (993, or 143 with STARTTLS) to the mail server | |

The server only answers GET and POST. If WebDAV is enabled for the site and a POST to `/mcp/` gets an IIS error page instead of the server's JSON, ask the host to turn WebDAV off for the folder.

## 2. Put the files in place

Build on your own computer (the host does not need SSH or Composer):

```sh
git clone https://github.com/cartwright-jp/php-imap-mcp.git
cd php-imap-mcp
composer install --no-dev --optimize-autoloader
```

Upload the whole folder (with `vendor\`) outside the web root, for example `D:\example.com\php-imap-mcp\`.

Create the public folder, for example `D:\example.com\wwwroot\mcp\`, and copy only these two files into it:

- `public\index.php`
- `contrib\iis\web.config` (it is kept outside `public\` because CI does not test it)

In the copied `index.php`, point `APP_ROOT` at the application folder, with forward slashes:

```php
const APP_ROOT = 'D:/example.com/php-imap-mcp';
```

## 3. Configure

On your own computer, from the application folder:

```sh
cp config.example.php config.php
php bin/generate-key.php            # goes into auth.oauth.key
php bin/generate-client-secret.php  # the hash goes into auth.oauth.clients[0].secret_hash; keep the secret for claude.ai
```

Edit `config.php`; the comments in `config.example.php` explain each key. On IIS, note in particular:

| Key | Value |
|---|---|
| `runtime.storage_dir` | a writable folder outside the web root, written with forward slashes |
| `auth.oauth.folders` | the Drafts and Sent folder names, when the mail server does not mark its special folders (`bin/check-config.php --login` shows what it finds) |

Upload `config.php`. File modes such as `chmod 600` do nothing on Windows: in the host's file manager, give the application pool's user read access to `config.php` and write access to the storage folder, and nobody else more than that.

Check the configuration and an IMAP login. Where you can run PHP on the host, run it there; otherwise run it on your own computer, which also tells you whether the mail server accepts the login:

```sh
php bin/check-config.php --login you@example.com
```

## 4. The site root

These rules go in the site root's `web.config` (for example `D:\example.com\wwwroot\web.config`; create it if there is none and keep anything already in it). They do what the site root `.htaccess` lines in deploy-xserver.md section 5 do, plus one more:

- The first sends `https://example.com/mcp` (no trailing slash) and everything under `/mcp/` to the server, even when IIS would otherwise redirect `/mcp` to `/mcp/`, or when the site root has its own catch-all rule.
- The second serves the OAuth metadata at the site root, where clients look first.

```xml
<configuration>
  <system.webServer>
    <rewrite>
      <rules>
        <rule name="php-imap-mcp: MCP endpoint" stopProcessing="true">
          <match url="^mcp(/.*)?$" />
          <action type="Rewrite" url="mcp/index.php" appendQueryString="true" />
        </rule>
        <rule name="php-imap-mcp: OAuth discovery at the site root" stopProcessing="true">
          <match url="^\.well-known/(oauth-authorization-server|openid-configuration|oauth-protected-resource)/mcp/?$" />
          <action type="Rewrite" url="mcp/index.php" />
        </rule>
      </rules>
    </rewrite>
  </system.webServer>
</configuration>
```

IIS runs the site root's rules before the folder's. If the site root already has a `<rewrite><rules>` section, add the two `<rule>` elements at its top, above any rule that sends unknown paths elsewhere (a CMS such as WordPress has one). `index.php` reads the original URL to decide what to answer, so both rules can rewrite to `mcp/index.php`.

## 5. Optional: IP restriction in IIS

PHP already refuses requests from addresses outside `auth.allowed_ips`, except on the login page. `web.config` has the same check as a commented-out rule, for refusing requests before PHP runs. URL Rewrite cannot match address ranges, so each range is written as a pattern; the patterns in the file are for Anthropic's two ranges. To use it, remove the comment markers around the rule and keep the patterns in step with `auth.allowed_ips`. The login page (`/mcp/authorize`) must stay open, because the user's browser opens it from anywhere; the rule leaves it out.

## 6. Check from outside

Add your own IP address to `auth.allowed_ips` while you check, then remove it.

```sh
u=https://example.com

# MCP endpoint: 401 with a WWW-Authenticate header, also without the trailing slash (not a 301, not an HTML error page)
curl -si -X POST "$u/mcp" -H 'Content-Type: application/json' -d '{}' | grep -iE '^HTTP|^location|^www-authenticate'
curl -si -X POST "$u/mcp/" -H 'Content-Type: application/json' -d '{}' | grep -iE '^HTTP|^www-authenticate'

# Protected resource metadata (2 places): "resource":"https://example.com/mcp/"
curl -s "$u/mcp/.well-known/oauth-protected-resource"
curl -s "$u/.well-known/oauth-protected-resource/mcp"

# Authorization server metadata (3 places, the same JSON): "issuer":"https://example.com/mcp"
curl -s "$u/.well-known/oauth-authorization-server/mcp"
curl -s "$u/.well-known/openid-configuration/mcp"
curl -s "$u/mcp/.well-known/openid-configuration"

# Plain HTTP is refused with 403 and "HTTPS required", not redirected
curl -si -X POST "http://example.com/mcp" -d '{}' | grep -iE '^HTTP|HTTPS'

# No file contents are served (each should answer with the server's JSON or an error, never the file)
curl -si "$u/mcp/web.config" | head -1
curl -si "$u/mcp/index.php" | head -1
```

Open `https://example.com/mcp/authorize` in a browser (from any address, for example a phone on mobile data). It should show the login page's error page ("ログインを続けられません"; the login page is in Japanese), which shows that the login page is outside the IP restriction.

When you are done, remove your address from `auth.allowed_ips` and check that the MCP endpoint now answers 403 from your address:

```sh
curl -si -X POST "$u/mcp/" -d '{}' | head -1
```

## 7. Connect from claude.ai

1. In claude.ai, open Settings, Connectors, and add a custom connector.
2. Enter a name and the URL `https://example.com/mcp/`.
3. Under the advanced settings, enter the OAuth client ID (`clients[].id` in `config.php`) and the client secret from step 3.
4. Connect. The login page opens: sign in with the mail address and password.
5. Back in claude.ai, the connector shows as connected.

The audit log then shows `auth_failed` (`missing`, the first 401), `oauth_login`, `oauth_token` and `tools/call`, in that order. It is the first place to look when something fails.
