#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 mcb29net
# SPDX-License-Identifier: MIT
#
# Run the integration tests against real Nextcloud, Mail, user_oidc and Stalwart servers.
# Needs docker, curl, git, jq, openssl and the Composer dependencies.
#
#   NEXTCLOUD_VERSION, STALWART_VERSION   Docker image tags
#   MAIL_VERSION, USER_OIDC_VERSION       release tags, the newest release by default
#   KEEP=1                                leave the containers running
set -euo pipefail
cd "$(dirname "$0")"

cleanup() {
	status=$?
	if [ $status -ne 0 ]; then docker compose logs --tail 40 stalwart || true; fi
	if [ -z "${KEEP:-}" ]; then docker compose down --volumes >/dev/null 2>&1 || true; fi
	exit $status
}
trap cleanup EXIT

download() { # app, version
	local version=$2
	if [ -z "$version" ]; then
		version=$(git ls-remote --tags --refs --sort=v:refname "https://github.com/nextcloud/$1" 'v*' | sed 's|.*/||' | grep -E '^v[0-9.]+$' | tail -n 1)
	fi
	echo "Using $1 $version"
	if [ "$(cat ".work/$1.version" 2>/dev/null || true)" != "$version" ]; then
		rm -rf ".work/apps/$1"
		curl -fsSL "https://github.com/nextcloud-releases/$1/releases/download/$version/$1-$version.tar.gz" | tar -xz -C .work/apps
		echo "$version" > ".work/$1.version"
	fi
}
mkdir -p .work/apps .work/certs
download mail "${MAIL_VERSION:-}"
download user_oidc "${USER_OIDC_VERSION:-}"
openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:P-256 -nodes -days 2 -subj '/CN=mail.example.test' \
	-addext 'subjectAltName=DNS:mail.example.test' -addext 'keyUsage=critical,digitalSignature,keyCertSign' \
	-keyout .work/certs/key.pem -out .work/certs/cert.crt 2>/dev/null

docker compose down --volumes >/dev/null 2>&1 || true
docker compose up --detach --quiet-pull

wait_for() { # description, command...
	local what=$1; shift
	for _ in $(seq 60); do if "$@" >/dev/null 2>&1; then return; fi; sleep 1; done
	echo "Timeout waiting for $what" >&2; return 1
}
stalwart() { # method, arguments
	local response
	response=$(curl -fsS -u admin:admin -H 'Content-Type: application/json' "http://$(docker compose port stalwart 8080)/jmap/" \
		-d "$(jq -n --arg method "$1" --argjson arguments "$2" '{using: ["urn:ietf:params:jmap:core", "urn:stalwart:jmap"], methodCalls: [[$method, $arguments, "0"]]}')") || return 1 # "set -e" is off inside wait_for
	if jq -e '.methodResponses[0] | .[0] == "error" or .[1].notCreated or .[1].notUpdated' <<<"$response" >/dev/null; then
		echo "$1 failed: $response" >&2; return 1
	fi
	jq -c '.methodResponses[0][1]' <<<"$response"
}
occ() { docker compose exec -T -u www-data "${OCC_ENV[@]}" nextcloud php occ "$@"; }
OCC_ENV=()

echo 'Setting up Stalwart'
wait_for Stalwart stalwart x:Bootstrap/get '{"ids": null}'
stalwart x:Bootstrap/set '{"update": {"singleton": {"defaultHostname": "mail.example.test", "defaultDomain": "example.test", "requestTlsCertificate": false, "generateDkimKeys": false, "tracer": {"@type": "Stdout", "enable": true, "level": "debug"}}}}' >/dev/null
docker compose restart stalwart >/dev/null 2>&1
domain() { stalwart x:Domain/query '{"filter": {"name": "example.test"}}' | jq -er '.ids[0]'; }
wait_for 'the default domain' domain
domain=$(domain)
user_role() { stalwart x:Role/get '{"ids": null}' | jq -er '.list[] | select(.description == "User") | .id'; }
wait_for 'the default roles' user_role
user_role=$(user_role)
stalwart x:Certificate/set "$(jq -n --rawfile cert .work/certs/cert.crt --rawfile key .work/certs/key.pem \
	'{create: {c: {certificate: {"@type": "Text", value: $cert}, privateKey: {"@type": "Text", secret: $key}}}}')" >/dev/null
role=$(stalwart x:Role/set "$(jq -n --arg user "$user_role" '{create: {r: {description: "Nextcloud sign-in", roleIds: {($user): true},
	enabledPermissions: {impersonate: true, sysAccountGet: true, sysAccountQuery: true, sysAccountCreate: true, sysDomainGet: true, sysDomainQuery: true}}}}')" | jq -r .created.r.id)
stalwart x:Account/set "$(jq -n --arg domain "$domain" --arg role "$role" '{create: {
	service: {"@type": "User", name: "nextcloud-sso", domainId: $domain, roles: {"@type": "Custom", roleIds: {($role): true}}, credentials: {"0": {"@type": "Password", secret: "Service-Pass-1234"}}},
	existing: {"@type": "User", name: "existing.user", domainId: $domain, aliases: {"0": {name: "nickname", domainId: $domain}}, credentials: {"0": {"@type": "Password", secret: "Existing-Pass-1234"}}},
	victim: {"@type": "User", name: "victim", domainId: $domain}}}')" >/dev/null
stalwart x:OAuthClient/set '{"create": {"c": {"clientId": "nextcloud", "description": "Nextcloud", "secret": "client-secret-1234",
	"grantTypes": {"authorizationCode": true, "refreshToken": true}, "scopes": {"mail": true},
	"redirectUris": {"https://cloud.example.test/apps/mail/integration/oidc-auth": true, "https://cloud.example.test/index.php/apps/mail/integration/oidc-auth": true}}}}' >/dev/null
docker compose restart stalwart >/dev/null 2>&1
wait_for Stalwart stalwart x:Domain/query '{}'

echo 'Setting up Nextcloud'
wait_for Nextcloud sh -c 'docker compose exec -T -u www-data nextcloud php occ status | grep -q "installed: true"'
docker compose exec -T nextcloud sh -c 'cp /certs/cert.crt /usr/local/share/ca-certificates/ && update-ca-certificates' >/dev/null 2>&1
occ security:certificates:import /certs/cert.crt
occ config:system:set allow_local_remote_servers --type=boolean --value=true >/dev/null
occ config:system:set overwrite.cli.url --value=https://cloud.example.test >/dev/null
occ app:enable mail user_oidc mail_oidc_sso
occ user_oidc:provider authentik --clientid=x --clientsecret=x --discoveryuri=https://auth.example.test/.well-known/openid-configuration >/dev/null
occ mail:provisioning:create --provisioning-domain='*' --email-template=%EMAIL% \
	--imap-user=%EMAIL% --imap-host=mail.example.test --imap-port=993 --imap-ssl-mode=ssl \
	--smtp-user=%EMAIL% --smtp-host=mail.example.test --smtp-port=465 --smtp-ssl-mode=ssl
OCC_ENV=(-e STALWART_SERVICE_PASSWORD=Service-Pass-1234)
occ mail_oidc_sso:configure --url=https://mail.example.test --service-account=nextcloud-sso@example.test --login-provider=authentik --create-accounts

docker compose exec -T -u www-data -w /var/www/html/custom_apps/mail_oidc_sso nextcloud \
	php vendor/bin/phpunit -c tests/integration/phpunit.xml "$@"
