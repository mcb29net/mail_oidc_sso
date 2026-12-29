# Mail OIDC SSO

Opens the [Stalwart](https://stalw.art) mailbox of a user in Nextcloud Mail as soon as they log in to Nextcloud with OpenID Connect. There is no password to enter and no button to click.

- Users log in to Nextcloud with your identity provider, for example Authentik.
- Stalwart keeps its own accounts and passwords. It does not need an OpenID Connect directory, so phones and desktop clients keep using normal passwords.
- Missing Stalwart accounts can be created at the first login.

## How it works

1. The user logs in with `user_oidc`. The app remembers the email address in the signed ID token.
2. The app asks Stalwart for an OAuth token for that address, using a service account that is allowed to impersonate users.
3. The app stores the token in the user's provisioned Mail account. Mail connects with XOAUTH2 and renews the token on its own.

If the token stops working, for example after a password change in Stalwart, the app gets a new one when the user next opens Mail.

## Requirements

- Nextcloud 33 to 35
- Nextcloud Mail 6.0 or newer
- `user_oidc` 8.13 or newer
- Stalwart 1.4 or newer, reachable from Nextcloud over HTTPS

## Security

**Nextcloud stores the password of a service account that can open every mailbox.** It is encrypted in the database, but anyone who fully controls the Nextcloud server can use it. Do not install this app if that is not acceptable.

- **Email addresses must be trustworthy.** Users of your identity provider must not be able to change their own address, because the address decides which mailbox opens. In Authentik this is the default (**System > Settings > Allow users to change email**).
- **Only one login provider is trusted**, the one you pass to `--login-provider`.
- The address in the Nextcloud profile is never trusted, because users can edit it.
- **Disabling a user** in the identity provider does not disable their Stalwart account. Disable it in Stalwart too.

## Setup

The examples use `cloud.example.org` for Nextcloud, `mail.example.org` for Stalwart and `authentik` as the identifier of the existing `user_oidc` provider.

### 1. Stalwart

Create these objects in the web interface.

**A role** named `Nextcloud sign-in`:

- extends the default `User` role
- enabled permissions: `impersonate`, `sysAccountGet`, `sysAccountQuery`, `sysDomainGet`, `sysDomainQuery`
- `sysAccountCreate` as well, if the app should create missing accounts

**An account**, for example `nextcloud-sso@example.org`, with only this role and a long random password. Do not enable two-factor authentication for it.

**An OAuth client**:

| Field | Value |
|---|---|
| Client ID | `nextcloud` |
| Secret | a long random value |
| Grant types | authorization code, refresh token |
| Scopes | mail |
| Redirect URIs | `https://cloud.example.org/apps/mail/integration/oidc-auth` and `https://cloud.example.org/index.php/apps/mail/integration/oidc-auth` |

Also add the IP address of Nextcloud to the allowed IP addresses. Stalwart could otherwise ban it after failed logins, which would cut off Mail for everybody.

### 2. Nextcloud Mail

In the administration settings of Mail, add an OpenID Connect provider:

| Field | Value |
|---|---|
| Email domain | `example.org` |
| IMAP and SMTP | `mail.example.org`, ports 993 and 465, SSL/TLS |
| Discovery URL | `https://mail.example.org/.well-known/openid-configuration` |
| Client ID and secret | those of the OAuth client in Stalwart |
| Scope | `openid offline_access urn:ietf:params:oauth:scope:mail` |

Then provision the accounts:

```sh
occ mail:provisioning:create --provisioning-domain=example.org --email-template=%EMAIL% \
  --imap-user=%EMAIL% --imap-host=mail.example.org --imap-port=993 --imap-ssl-mode=ssl \
  --smtp-user=%EMAIL% --smtp-host=mail.example.org --smtp-port=465 --smtp-ssl-mode=ssl
```

If Stalwart has a private IP address, Nextcloud also needs `occ config:system:set allow_local_remote_servers --type=boolean --value=true`.

### 3. This app

From the Nextcloud directory:

```sh
git clone https://github.com/mcb29net/mail_oidc_sso custom_apps/mail_oidc_sso
occ app:enable mail_oidc_sso
occ mail_oidc_sso:configure --url=https://mail.example.org \
  --service-account=nextcloud-sso@example.org --login-provider=authentik --create-accounts
occ mail_oidc_sso:check
```

Leave out `--create-accounts` to manage Stalwart accounts yourself. The command asks for the password of the service account. In scripts, set `STALWART_SERVICE_PASSWORD` instead.

Users who are already logged in must log in again once.

## Good to know

- Accounts created by the app have no password. Set one in Stalwart for users who want to use a phone or desktop client.
- Mail for a new user is rejected until their Stalwart account exists.
- After a failure, the app waits five minutes before it tries again for the same user. If Stalwart refuses the service account, it stops for one hour or until you run `mail_oidc_sso:configure` again.
- Errors are in the Nextcloud log under `mail_oidc_sso`. They never prevent a login.

## Development

```sh
composer install
composer test:unit         # no server needed
composer test:integration  # starts real Nextcloud, Mail, user_oidc and Stalwart servers in Docker
composer cs:check
composer psalm             # needs PHP 8.3.16 or newer
```

This app uses internal classes of Mail, which can change in any release. The integration tests therefore also run every week against the newest releases. Run them before you update Mail:

```sh
NEXTCLOUD_VERSION=35 MAIL_VERSION=v6.0.0 composer test:integration
```

## License

[MIT](LICENSE). Nextcloud Mail and `user_oidc`, whose code this app calls, are licensed under the AGPL.
