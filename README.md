# Support Access Manager

Support Access Manager is a lightweight PHP class for WordPress that allows temporary admin accounts to be created with expiration and access limits. It can be easily dropped into any project or installed via Composer.

✅ Create temporary admin accounts  
✅ Set expiration times (e.g., auto-delete after 24 hours)  
✅ Limit number of logins per account  
✅ Secure login URLs for support access  
✅ Cron-based cleanup of expired accounts  
✅ Optional PII anonymization so support techs can work in the admin without seeing sensitive customer data  

![Support Access Manager Screenshot](https://raw.githubusercontent.com/derekashauer/support-access-manager/main/screenshot.jpg)

## Install via Composer (Recommended)
To include Support Access Manager in your WordPress plugin or theme, add it as a dependency:

```sh
composer require derekashauer/support-access-manager
```

Then run:

```sh
composer update
```

### Usage

Once installed be sure to include the autoload file:

```php
require_once ABSPATH . 'vendor/autoload.php';
```

## Manually Include the Class
If you prefer not to use Composer, simply download `class-support-access-manager.php` and include it in your project:

```php
require_once 'path/to/class-support-access-manager.php';
```

## Usage

### Basic Usage (Single Instance)
```php
// Get the instance with default settings
Support_Access_Manager::instance();

// Or get the instance with custom settings
Support_Access_Manager::instance( array(
    'menu_label' => 'Support Users',
    'menu_slug'  => 'support-users',
    'textdomain' => 'my-plugin',
    'defaults'   => array(
        'duration'      => 2,
        'duration_unit' => 'days',
        'role'          => 'editor',
    ),
) );
```

### Custom Instance
If you need a completely separate instance with its own settings, you can extend the class:

```php
class My_Custom_Support_Access extends Support_Access_Manager {
    // Override the singleton functionality
    public static function instance( $args = array() ) {
        return new self( $args );
    }

    // Make constructor public
    public function __construct( $args = array() ) {
        parent::__construct( $args );
    }
}

// Create your custom instance
$my_support = My_Custom_Support_Access::instance( array(
    'menu_slug'   => 'my-custom-support',
    'menu_label'  => 'My Custom Support',
    'parent_slug' => 'tools.php',
    'textdomain'  => 'my-plugin',
) );
```

This approach allows you to:
1. Have multiple instances with different settings
2. Override or extend functionality
3. Place the menu item in different locations
4. Use your own translations

### Menu Settings

- `menu_slug` (string) - The URL slug for the admin page
  - Default: 'support-access'
  - Example: 'temp-users'

- `menu_label` (string) - The text shown in the admin menu
  - Default: 'Support Access'
  - Example: 'Temporary Users'

- `parent_slug` (string) - Where to place the menu item
  - Default: 'users.php' (Users menu)
  - Common values: 'tools.php', 'options-general.php', 'settings.php'

- `textdomain` (string) - Text domain for translations
  - Default: 'support-access'
  - Example: 'my-plugin'
  - Use your plugin's textdomain to provide your own translations

### Form Defaults

The `defaults` array allows you to set default values for all form fields:

- `duration` (int) - Default number for duration
  - Default: 1
  - Example: 2

- `duration_unit` (string) - Default time unit
  - Default: 'weeks'
  - Options: 'hours', 'days', 'weeks', 'months'

- `timeout` (int|string) - Default link timeout in hours
  - Default: '' (empty string)
  - Example: 24 (link expires after 24 hours)
  - Set to empty string for no timeout

- `usage_limit` (int|string) - Default usage limit
  - Default: '' (empty string)
  - Example: 3 (link can be used 3 times)
  - Set to 0 or empty string for unlimited uses

- `role` (string) - Default WordPress role
  - Default: 'administrator'
  - Options: Any valid WordPress role ('editor', 'author', etc.)

- `locale` (string) - Default language
  - Default: '' (site default)
  - Example: 'es_ES' (Spanish)
  - Use WordPress locale codes

- `anonymize_level` (string) - Default PII masking level pre-selected on the form
  - Default: 'off'
  - Options: 'off', 'low', 'medium', 'high', 'custom'
  - See [PII Anonymization](#pii-anonymization) below

### Example Configurations

#### Set custom defaults for menu label, duration, role

```php
new Support_Access_Manager( array(
    'menu_label' => 'Contractor Access',
    'defaults'   => array(
        'duration'      => 1,
        'duration_unit' => 'months',
        'role'          => 'author',
    ),
) );
```

#### Set custom defaults for login link timeout, usage limit, language

```php
new Support_Access_Manager( array(
    'defaults' => array(
        'timeout'       => 48,
        'usage_limit'   => 5,
        'role'          => 'editor',
        'locale'        => 'es_ES',
    ),
) );
```

#### Use custom text domain

```php
new Support_Access_Manager( array(
    'textdomain' => 'my-plugin',
) );
```

Then in your plugin's translation files, you can include translations for all the strings used by Support Access Manager.

### Notes

- All default values can be overridden when creating individual temporary users
- The menu will only be visible to users with the 'manage_options' capability
- Temporary users are automatically deleted when they expire
- Access URLs can be configured to expire independently of the user account

---

## PII Anonymization

When creating a temporary user you can choose an **Anonymize PII** level. While that
support user is logged in, sensitive data (emails, names, phone numbers, addresses, etc.)
is masked **for their session only** — the underlying data is never modified and other
users are never affected.

This lets a support technician work throughout the admin area without seeing your
customers' personal information.

### How it works

Masking happens at read time by filtering `get_user_metadata`, `get_post_metadata`, and
configured `option_{$name}` reads. Detection is automatic and requires no configuration:

1. **Key-name matching** — a meta/option key is masked when it contains a known PII term
   (`email`, `phone`, `billing`, `first_name`, `shipping_postcode`, …). Keys are tokenized
   so unrelated keys aren't caught, and a **skip list** (`template`, `label`, `subject`,
   `field`, …) prevents field definitions and settings from being masked
   (e.g. `email` is masked but `email_template` is not).
2. **Value scanning** (medium/high) — values that look like an email, phone number, or IP
   address are masked even under an unfamiliar key.

Masks are shape-preserving (e.g. `j***@e***.com`, `••••••42`) so records stay
distinguishable.

In the automatic (heuristic) path, purely numeric values are **never** masked.
Order totals, tax, counts and coordinates are used in calculations, and masking
would change their type and could break other plugins. As a result, PII detected
only by heuristics and stored as digits only (e.g. a phone number saved as
`5551234567` under an unknown key) may remain visible; formatted numbers
(`555-123-4567`) are still masked. Fields that are *known* to be PII — such as
the WooCommerce getters below — are masked even when numeric.

### Masking data behind getter/output filters

Some data isn't read through core meta/option filters — for example
WooCommerce order and customer objects (which use their own CRUD getters, and
store data in custom tables under High-Performance Order Storage). For these,
the masker can be attached to any filter hook via
`support_access_anonymize_filters`:

```php
add_filter( 'support_access_anonymize_filters', function ( $hooks, $user_id ) {
    $hooks[] = 'my_plugin_get_member_email';
    $hooks[] = 'my_plugin_get_member_phone';
    return $hooks;
}, 10, 2 );
```

WooCommerce order/customer getters (billing/shipping name, company, address,
email, phone, postcode, customer IP and note) are included as **built-in
defaults** when WooCommerce is active, so those screens are masked on both
legacy and HPOS storage out of the box. Values passing through a listed hook
are masked even when numeric, since listing the hook is an explicit declaration
that the field is PII.

### Modern (React / REST) admin screens

Screens like the WooCommerce Analytics **Customers** and **Orders** reports are
React apps fed by the REST API, so they bypass meta/option/getter filters. PII
is masked in REST responses too, by applying the same key-name detection
recursively to the response data (so `email`, `billing.phone`, `postcode`, …
are masked while `id`, `orders_count`, `total_spent` and other skip-listed keys
are left intact).

To avoid ever saving a masked value back over real data, only read-only routes
are scanned by default (`wc-analytics`, `wp/v2/users`). Add display-only routes
with the `support_access_anonymize_rest_routes` filter:

```php
add_filter( 'support_access_anonymize_rest_routes', function ( $prefixes, $user_id ) {
    $prefixes[] = 'my-plugin/v1/reports';
    return $prefixes;
}, 10, 2 );
```

> Combined display-name fields (a single `name` key, as in the Analytics
> Customers "Name" column) are only masked at the **High** level, because
> matching a bare `name` token everywhere would over-mask unrelated fields
> (product names, post names, etc.). Medium masks `first_name`/`last_name`,
> email, phone and address. Use High, or add `name` via the custom level /
> `support_access_pii_key_terms`, to hide combined name fields.

### Levels

| Level | Behavior |
|-------|----------|
| `off` | No masking (default). |
| `low` | Key-name matching only. Fewest false positives. |
| `medium` | Key-name matching + value scanning + core display-name masking. Recommended. |
| `high` | Adds broader, more ambiguous match terms (`name`, `account`, `note`, …). |
| `custom` | Define your own match terms and skip terms in the form. |

> Core `user_email` in the native Users list table lives in the `wp_users` table, which has
> no read filter, so core-field masking (display names in author/comment output) is
> best-effort. The user-meta / post-meta / option layer is the robust guarantee.

### Configuring PII fields for your plugin

Because this class is meant to be embedded inside your own plugin, you can declare exactly
which fields hold PII via the `anonymize` config — no third-party opt-in needed:

```php
Support_Access_Manager::instance( array(
    'defaults' => array(
        'anonymize_level' => 'medium',
    ),
    'anonymize' => array(
        'user_meta_keys' => array( 'my_customer_reference', 'crm_contact_id' ),
        'post_meta_keys' => array( '_internal_customer_note' ),
        'options'        => array( 'my_plugin_admin_contact_email' ),
        'extra_terms'    => array( 'taxid', 'membership' ), // added to the match set
        'exclude_keys'   => array( 'product_name' ),        // never mask these
    ),
) );
```

### Filters

Every filter receives the support user's ID as a second argument.

```php
// Add or remove match / skip terms.
add_filter( 'support_access_pii_key_terms',  function ( $terms, $user_id ) { return $terms; }, 10, 2 );
add_filter( 'support_access_pii_skip_terms', function ( $terms, $user_id ) { return $terms; }, 10, 2 );

// Force-include exact keys.
add_filter( 'support_access_anonymize_user_meta', function ( $keys, $user_id ) { return $keys; }, 10, 2 );
add_filter( 'support_access_anonymize_post_meta', function ( $keys, $user_id ) { return $keys; }, 10, 2 );
add_filter( 'support_access_anonymize_options',   function ( $keys, $user_id ) { return $keys; }, 10, 2 );

// Never mask these keys.
add_filter( 'support_access_anonymize_exclude_keys', function ( $keys, $user_id ) { return $keys; }, 10, 2 );

// Toggle value scanning, or force masking on/off entirely.
add_filter( 'support_access_anonymize_enable_value_scan', '__return_true' );
add_filter( 'support_access_is_anonymized', function ( $enabled, $user_id ) { return $enabled; }, 10, 2 );

// Attach the masker to any getter/output filter (not WooCommerce specific).
add_filter( 'support_access_anonymize_filters', function ( $hooks, $user_id ) { return $hooks; }, 10, 2 );
```

---

## License

This project is licensed under the **MIT License**.

See the [LICENSE](LICENSE) file for details.

---

## Contributing

If you'd like to contribute, fork the repository and submit a pull request. Issues and feature requests are welcome.

---

## Author

**Derek Ashauer**  
[GitHub](https://github.com/derekashauer)

My Plugins: [Conversion Bridge](https://conversionbridgewp.com) | [WP Sunshine](https://www.wpsunshine.com) | [Sunshine Photo Cart](https://www.sunshinephotocart.com)
