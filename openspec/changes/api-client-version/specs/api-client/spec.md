# Delta for api-client

## ADDED Requirements

### Requirement: Client version identifier

The plugin MUST identify itself to the APIs with a client version string in the format
`<plugin-slug>.<plugin-version>`, where `<plugin-slug>` is `iloveimg-wp-compress` and
`<plugin-version>` is `Ilove_Img_Compress_Plugin::VERSION`. The string MUST NOT contain the
`iloveimg-php` SDK version.

#### Scenario: Version string for the current release
- GIVEN `Ilove_Img_Compress_Plugin::VERSION` is `3.0.0`
- WHEN the plugin builds its client version
- THEN the value is `iloveimg-wp-compress.3.0.0`

#### Scenario: Version bump
- GIVEN a release changes `Ilove_Img_Compress_Plugin::VERSION` to `3.1.0`
- WHEN the plugin builds its client version
- THEN the value is `iloveimg-wp-compress.3.1.0` with no other code change

### Requirement: Version sent on SDK requests

Every request made through the `ilovepdf/iloveimg-php` SDK (compress tasks) MUST send the client
version as the `v` parameter instead of the SDK default `php.X.Y.Z`.

#### Scenario: Compress task
- GIVEN the plugin has loaded
- WHEN a compress task calls the API through the SDK (start, upload, process, download)
- THEN each request carries `v=iloveimg-wp-compress.<version>`

#### Scenario: Patch no longer applies
- GIVEN a new SDK revision changes the patched code
- WHEN `composer install` runs
- THEN the install MUST fail instead of silently shipping an unpatched SDK

### Requirement: Version sent on account requests

Requests to `api.ilovepdf.com/v1/user` MUST include the client version as `v`.

#### Scenario: Register and login
- GIVEN an admin submits the register or login form
- WHEN the plugin POSTs to the user endpoint
- THEN the request body includes `v=iloveimg-wp-compress.<version>`

#### Scenario: Account data
- GIVEN a connected account
- WHEN the plugin GETs the user's account data (admin notice check or account settings page)
- THEN the request URL includes the query parameter `v=iloveimg-wp-compress.<version>`
