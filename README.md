# mail_oidc_sso

Ouvre automatiquement la boîte Stalwart dans Nextcloud Mail quand l'utilisateur se connecte à Nextcloud avec Authentik.
À chaque connexion, l'app crée le compte Mail si besoin et y copie le jeton OIDC. Mail le renouvelle ensuite seul.

Testé avec Nextcloud 35.0.4, Mail 6.0.0, user_oidc 8.13.0, Authentik 2026.8.7 et Stalwart 1.4.0.

Dans les exemples, remplacer `example.org`, `auth.example.org`, `cloud.example.org`, `mail.example.org` et l'ID client `nextcloud`.

## 1. Authentik

1. **Customization > Property Mappings** : créer un *Scope Mapping*, scope `urn:ietf:params:oauth:scope:mail`, expression `return {}`.
2. Dans le provider OAuth2 de Nextcloud :
   - ajouter aux scopes ce mapping et `offline_access` ;
   - grant types : `authorization_code` et `refresh_token` ;
   - choisir une clé de signature RSA ;
   - ajouter l'URI de redirection `https://cloud.example.org/apps/mail/integration/oidc-auth`.

## 2. Stalwart

Attention : une fois l'annuaire OIDC actif, les mots de passe locaux ne marchent plus en IMAP/SMTP.
Prévoir des mots de passe d'application pour les téléphones et Thunderbird, et garder un accès administrateur de secours.

Créer un annuaire OpenID Connect :

| Champ | Valeur |
|---|---|
| `issuerUrl` | `https://auth.example.org/application/o/nextcloud/` (avec le `/` final) |
| `claimUsername` | `email` |
| `acceptedAudiences` | `nextcloud` (l'ID client) |
| `allowIdTokenClaims` | `true` (les jetons d'accès d'Authentik contiennent un `nonce`) |
| `unscopedTokens` | `reject` (à ne pas changer : c'est ce qui bloque les ID tokens) |

Puis le choisir dans **Authentication > directoryId** et redémarrer Stalwart.

## 3. Nextcloud

Depuis le dossier de Nextcloud :

```sh
git clone https://github.com/mcb29net/mail_oidc_sso custom_apps/mail_oidc_sso

occ user_oidc:provider authentik --scope="openid email profile offline_access urn:ietf:params:oauth:scope:mail"

occ mail:provisioning:create --provisioning-domain=example.org --email-template=%EMAIL% \
  --imap-user=%EMAIL% --imap-host=mail.example.org --imap-port=993 --imap-ssl-mode=ssl \
  --smtp-user=%EMAIL% --smtp-host=mail.example.org --smtp-port=465 --smtp-ssl-mode=ssl

occ app:enable mail_oidc_sso
```

`authentik` est l'identifiant du provider user_oidc existant.

Dans les paramètres d'administration de Mail, ajouter un fournisseur OpenID Connect pour le domaine `example.org`,
avec les mêmes serveurs, les mêmes scopes, et **le même ID client et le même secret** que user_oidc.

Vérifier :

```sh
occ mail_oidc_sso:check
```

Les utilisateurs déjà connectés doivent se reconnecter une fois.

## À savoir

- Ne pas désactiver Mail : à la réactivation, Mail 6.0.0 supprime tous les comptes provisionnés (sans cette app aussi).
  Les mails restent dans Stalwart et chaque compte revient à la connexion suivante de l'utilisateur.
- Laisser `store_login_token` de user_oidc désactivé.
- Un nouvel utilisateur ne reçoit du courrier qu'après sa première connexion à Nextcloud, suivie du cron ou de l'ouverture de Mail.
- L'app utilise des classes internes de Mail : la retester avant chaque mise à jour de Mail.

## Licence

MIT, voir `LICENSE`. Nextcloud Mail et user_oidc, dont l'app utilise le code, sont sous AGPL.
