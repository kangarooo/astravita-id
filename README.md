# AstraVita ID

WordPress login plugin for the AstraVita social network.

- **Smart-ID login and 16+ check** through any OpenID Connect broker (eID Easy, Dokobit, Signicat, Authentigate). The account is created only after Smart-ID shows the minimum age.
- **Login options on `wp-login.php`**, each switched on in the settings: Smart-ID (always), Google, Microsoft, Facebook, LinkedIn, GitHub, X, Discord, an email login link (no password), and username + password. "Smart-ID only" hides all the others.
  - A social account never creates an account. A Smart-ID verified 16+ member connects it once under **Profile → My login connections**, then logs in with one click. Kids accounts cannot connect.
  - Only a salted hash of the social account's id is stored: no email, name or photo. Only the member sees their connections, and can disconnect them.
  - The email link works once, for 15 minutes, and only for verified accounts. Opening it shows a "Log in" button, so mail scanners that open links cannot use it up. The page gives the same answer for any email, so it doesn't reveal who has an account.
- **Other switches:** social logins from other plugins (Nextend etc.), and "verify once, then any method".
- **Temporary-email blocking:** about 11,700 disposable domains ([disposable-email-domains](https://github.com/disposable-email-domains/disposable-email-domains), CC0), refreshed weekly. It also checks that the domain can receive mail, looks up how new the domain is (RDAP), and scores how real the name part looks.
- **Sign-up attempt log** (Users → Sign-up attempts), one row per visitor. It shows:
  - temp-email tries and the first email, then the email used after;
  - whether the email looks real or fake, and the domain's age;
  - whether they ticked "16+" and what Smart-ID returned;
  - flags such as *Temp email first, then another email*, *Said 16+, Smart-ID shows under age*, *Said 16+, never finished Smart-ID*.
- **No emails as public names:** if a username, display name, nickname or BuddyPress name is an email, the public name, profile address and @name become `member-xxxxxx` (or the existing @name). It works for accounts made by any form or plugin; the login stays the same. Older accounts are cleaned the next time they are saved.
- **Content gate:** only Smart-ID verified members can post, comment, upload, and post BuddyPress activity or create groups. Everyone else reads. Admins are never limited.
- **Under 16 (setting):** Smart-ID showing under 16 gives a kids account that can only open the theatre page (default `/theatre/`, filled by the Story Theatre plugin). Kids read but cannot post, comment, upload, create a site or open member sites. At 16, logging in with Smart-ID turns it into a normal account. Or choose "No account under 16".
- **AstraVita bar:** moved to the separate [AstraVita Theme](https://github.com/kangarooo/astravita-theme-plugin) plugin. Without it, "Create my site" is on the member's profile page.
- **Multisite (network of sites):** network-activate it.
  - Network Settings → "Both sites and user accounts can be registered".
  - Sign-up on `wp-signup.php` gets the same steps: email check, 16+ tick, Smart-ID. No site is made at sign-up.
  - Verified 16+ members get their own site only when they press "Create my site": one each, address = username (`anna.astravita.pro`), admin only of their own site.
  - Free sites use only the main themes (setting); paid sites (Network Admin → Sites → Edit → AstraVita plan) can also use their own theme.
  - Members can also publish their BuddyPress posts on their own site.
  - Settings are network-wide (Network Admin → Settings → AstraVita ID). The broker gets one return address on the main site.
- **BuddyPress:** uses the normal WordPress login. Registration follows the site:
  - **BuddyPress has a sign-up page** (`/register`): BuddyPress sends `wp-signup.php` there itself and this plugin leaves that alone. It adds its steps to the BuddyPress form: a choice of Smart-ID or email and password, the 16+ tick, the email check and log, and an own site for Smart-ID members.
  - **No BuddyPress, or no sign-up page:** `wp-signup.php` (Multisite) or `wp-login.php?action=register` is used, with the same steps.
  - Smart-ID way: no password. Profile fields from the form are saved after Smart-ID; the chosen name is shown, first and last name come from Smart-ID.
  - Email and password way (setting, on by default; needs password login on): those members can read; posting and an own site need Smart-ID.
  - The Name field comes first and suggests a username (`Jānis Bērziņš` → `janis-berzins`) until the person types their own.
  - The username is corrected while typing (`Jānis B.` → `janisb`) with the reason under the field. Hyphens are allowed; a dot becomes a hyphen (`janis.berzins` → `janis-berzins`) with a warning, because the username is also the site address; without JavaScript `Anna` is accepted as `anna`.
  - The password starts empty and hidden, with an eye button; WordPress' random password is not filled in.
  - Smart-ID buttons use its official green (`#05b7ae`) and icon, from the [free login buttons](https://www.smart-id.com/e-service-providers/smart-id-branding/).
  - Smart-ID not set up yet: only the email way is shown.
  - Sign-up through the BuddyPress REST API is closed, because it skips the 16+ tick and the email check.

## Setup

1. Activate the plugin. Turn on **Settings → General → Anyone can register**.
2. **Settings → AstraVita ID**: enter the broker issuer URL, client ID and secret. Register the shown redirect URI with the broker. Set the claim that holds the birth date (often `birthdate`, needs the `profile` scope).
3. Optional, in `wp-config.php`:
   ```php
   define( 'AVID_OIDC_CLIENT_SECRET', '...' ); // keep the secret out of the database
   define( 'AVID_ADMIN_BYPASS', true );         // emergency admin password login at wp-login.php?admin
   ```
4. Social logins: in the settings, switch a provider on and enter its Client ID and secret (where to get them is shown next to each). Register the one return URL shown there (`wp-login.php?action=avid_social_cb`) with every provider. Secrets can go in `wp-config.php` instead, e.g. `define( 'AVID_GOOGLE_SECRET', '...' );`.
5. Front-end pages: shortcodes `[astravita_register]` and `[astravita_login]`.

## Privacy

- The personal code and birth date are never stored. An account stores only `avid_age_verified`, the date, the method, and a salted hash of the broker's subject ID.
- The attempt log keeps emails for the retention period (default 30 days, then deleted daily). IP addresses and browsers are stored only as salted hashes.

## For other plugins

```php
avid_is_verified_adult( $user_id ); // bool
add_action( 'avid_user_verified', fn( $user_id ) => ... );
add_action( 'avid_under_age_attempt', fn( $context ) => ... );
```

## Tests

```bash
wp eval-file wp-content/plugins/astravita-id/tests/test-unit.php
MOCK_DIR=/tmp/mock php -S 127.0.0.1:8898 tests/mock-oidc.php   # fake broker
tests/e2e.sh /path/to/wordpress /tmp/mock                       # site on 127.0.0.1:8897
tests/e2e-social.sh /path/to/wordpress /tmp/mock                # needs tests/mu-social-mock.php in mu-plugins
tests/e2e-multisite.sh /path/to/multisite /tmp/mock <server-ip>  # subdomain network avtest.test
WP="wp --path=..." tests/e2e-bp-signup.sh avtest.test <server-ip> /tmp/mock  # with and without BuddyPress
```

Multisite needs port 80 (WordPress refuses network URLs with a port). Running it in a container such as `php:8.3-apache` works.

## Not built yet

Apple, Bluesky and Telegram logins, passkeys, AI face age check (Level 3), the Story Theatre content engine (plugin 7), parent links for kids accounts, Postiz sharing (plugin 6). See the Notion spec.
