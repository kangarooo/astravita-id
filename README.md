# AstraVita ID

WordPress login plugin for the AstraVita social network.

- **Smart-ID login and 16+ check** through any OpenID Connect broker (eID Easy, Dokobit, Signicat, Authentigate). The account is created only after Smart-ID shows the minimum age.
- **Login method switches:** password, social logins from other plugins, "Smart-ID only", and "verify once, then any method".
- **Temporary-email blocking:** about 11,700 disposable domains ([disposable-email-domains](https://github.com/disposable-email-domains/disposable-email-domains), CC0), refreshed weekly. It also checks that the domain can receive mail, looks up how new the domain is (RDAP), and scores how real the name part looks.
- **Sign-up attempt log** (Users → Sign-up attempts), one row per visitor. It shows:
  - temp-email tries and the first email, then the email used after;
  - whether the email looks real or fake, and the domain's age;
  - whether they ticked "16+" and what Smart-ID returned;
  - flags such as *Temp email first, then another email*, *Said 16+, Smart-ID shows under age*, *Said 16+, never finished Smart-ID*.
- **Content gate:** only Smart-ID verified members can post, comment, upload, and post BuddyPress activity or create groups. Everyone else reads. Admins are never limited.
- **Under 16 (setting):** Smart-ID showing under 16 gives a kids account that can only open the theatre page (default `/theatre/`, filled by the Story Theatre plugin). Kids read but cannot post, comment, upload, create a site or open member sites. At 16, logging in with Smart-ID turns it into a normal account. Or choose "No account under 16".
- **AstraVita bar:** a Facebook-style top bar on every site: logo, search, main menu of all AstraVita activities, "Create my site", messages and notifications (BuddyPress), account menu. Links come from the main site's menu location "AstraVita bar"; give a menu item the CSS class `icon-theatre`, `icon-events`, `icon-learn`, `icon-votes`, `icon-shop`, `icon-groups`… for its icon. Without a menu it uses BuddyPress pages and the pages theatre, events, learn, votes and shop.
- **Multisite (network of sites):** network-activate it.
  - Network Settings → "Both sites and user accounts can be registered".
  - Sign-up on `wp-signup.php` gets the same steps: email check, 16+ tick, Smart-ID. No site is made at sign-up.
  - Verified 16+ members get their own site only when they press "Create my site": one each, address = username (`anna.astravita.pro`), admin only of their own site.
  - Free sites use only the main themes (setting); paid sites (Network Admin → Sites → Edit → AstraVita plan) can also use their own theme.
  - Members can also publish their BuddyPress posts on their own site.
  - Settings are network-wide (Network Admin → Settings → AstraVita ID). The broker gets one return address on the main site.
- **BuddyPress:** uses the normal WordPress login. Its `/register` page is replaced by this registration (setting), or its sign-up email is checked too.

## Setup

1. Activate the plugin. Turn on **Settings → General → Anyone can register**.
2. **Settings → AstraVita ID**: enter the broker issuer URL, client ID and secret. Register the shown redirect URI with the broker. Set the claim that holds the birth date (often `birthdate`, needs the `profile` scope).
3. Optional, in `wp-config.php`:
   ```php
   define( 'AVID_OIDC_CLIENT_SECRET', '...' ); // keep the secret out of the database
   define( 'AVID_ADMIN_BYPASS', true );         // emergency admin password login at wp-login.php?admin
   ```
4. Front-end pages: shortcodes `[astravita_register]` and `[astravita_login]`.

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
tests/e2e-multisite.sh /path/to/multisite /tmp/mock <server-ip>  # subdomain network avtest.test
```

Multisite needs port 80 (WordPress refuses network URLs with a port). Running it in a container such as `php:8.3-apache` works.

## Not built yet

Passkeys, AI face age check (Level 3), the Story Theatre content engine (plugin 7), parent links for kids accounts, Postiz sharing (plugin 6). See the Notion spec.
