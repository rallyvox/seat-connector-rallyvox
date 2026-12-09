**[简体中文](README.zh-CN.md)**

# RallyVox Connector for SeAT

A [SeAT Connector](https://github.com/zenobio93/seat-connector) driver that plugs [RallyVox](https://rallyvox.app) voice into SeAT 5. It does not touch your other connector drivers, so you can start with one squad and widen access step by step.

- **One-click voice access** – members click a button in SeAT and land in voice. No password, no client to install.
- **Access groups and roles** – map corporations, alliances, titles, squads or SeAT roles to RallyVox access groups (stackable) and roles.
- **Instant removal** – a member who leaves the corporation is demoted, kicked or banned, according to the mode you choose.
- **Blacklist sync** – map hostile entities to a Blacklist set; matches are banned and cannot be re-added.
- **Director tools** – voice activity report, channel roll call (PAP) with CSV export, shared-device review and a fleet alert sender.

## Status: beta

This plugin is in beta. What has been tested: PHPUnit against the real `eveseat/web 5.0.35` and `warlof/seat-connector 3.1.2` packages (including the connector's own policy code and queue job, the 20 % removal guard and the automatic filtering of stale channel and access group mappings), and end-to-end runs against real RallyVox v0.7.0 and v0.8.x servers (connection test, sets, sign-in links, batched policy sync, kick and ban, roll call and reports, 128-character nicknames and self-service aliases).

Not fully tested yet: installing on a production SeAT 5 site (Docker and bare metal), the six plugin pages on a live site, and Horizon queue workers. If something does not work, please [open an issue](https://github.com/rallyvox/seat-connector-rallyvox/issues) with your SeAT version and the entry from **Connector → Logs**. Reported problems are fixed first.

**Early adopters wanted.** During the beta we are looking for 2–3 corporations or communities willing to try the plugin. [Open an issue](https://github.com/rallyvox/seat-connector-rallyvox/issues) to get in touch: the author helps you install and configure it one-on-one, and the problems you run into are fixed first.

## Requirements

| | Version |
| --- | --- |
| SeAT | 5.x (`eveseat/web ^5.0`, PHP 8.2+) |
| SeAT Connector | `warlof/seat-connector ^3.0` (installed automatically) |
| RallyVox | 0.7.0 or newer |

SeAT 4 is not supported. On the RallyVox side, basic sync works from 0.5.4, 128-character nicknames and the self-service alias need 0.6.1 or newer, and the full external-management safeguards (locked external identities and nicknames, automatic re-linking of orphaned accounts) need 0.7.0 or newer.

## 1. Create a bot token in RallyVox

Sign in to RallyVox as the channel owner or the site admin, open **Community settings → Integrations → API tokens** and create a token with these scopes:

| Scope | Used for |
| --- | --- |
| `members:read` | connection test, sets, activity report, roll call |
| `members:write` | creating, updating, kicking and banning members; sign-in links |
| `alerts:write` | fleet alert sender |
| `audit:read` | shared-device page (optional) |

The token is shown once. In RallyVox, set the role authority under **EVE Integration** to **External system managed** so SeAT is the single source of truth for roles.

## 2. Install

During the beta the package is not on Packagist yet, so neither `SEAT_PLUGINS=rallyvox/seat-connector-rallyvox` nor a plain `composer require rallyvox/seat-connector-rallyvox` can find it. Install it from GitHub as shown below. As soon as the plugin has been validated on a live SeAT site and published on Packagist, the one-line `SEAT_PLUGINS` install will be back here.

### Bare metal

Run as the user that owns your SeAT installation, from the SeAT directory. The first `composer` command registers this GitHub repository as a package source, the second installs the latest beta:

```bash
php artisan down
composer config repositories.rallyvox vcs https://github.com/rallyvox/seat-connector-rallyvox
composer require rallyvox/seat-connector-rallyvox:^0.1@beta
php artisan vendor:publish --force --all
php artisan migrate
php artisan seat:cache:clear
php artisan config:cache
php artisan route:cache
php artisan up
```

### Docker

The official SeAT Docker image installs the packages listed in `SEAT_PLUGINS` by name when the containers start, so it can only pull packages published on Packagist. During the beta you can:

- build your own image on top of `eveseat/seat` that runs the two `composer` commands above. We have not tested this path yet: [open an issue](https://github.com/rallyvox/seat-connector-rallyvox/issues) and the author will help you set it up;
- or wait for the Packagist release, then add `rallyvox/seat-connector-rallyvox` to `SEAT_PLUGINS` in your `.env` (comma-separated if you already have plugins) and restart the stack.

## 3. Configure

1. **RallyVox → Settings** (SeAT administrators only): enter the Base URL and the bot token, then **Save and Test**. The page reports the community name, the number of channels and access groups, and the scopes the token really has.
2. **Connector → Settings**: choose the `rallyvox` driver and click **Update Sets**.
3. **Connector → Access Management**: map your corporations, alliances, titles, squads, roles or single users to the sets.
4. Members open **Connector → Identities** and click **Join Server** on the RallyVox card.

### Settings

| Setting | Default | Meaning |
| --- | --- | --- |
| Base URL | – | Address of your RallyVox community, for example `https://voice.example.com` |
| Bot Token | – | Stored encrypted in the SeAT database; only the first 12 characters are shown afterwards |
| Nickname Format | `[%corp_ticker%] %main_name%` | Also available: `%corp_name%`, `%alliance_ticker%`, `%alliance_name%`, `%alias%`. Cut to 128 characters. A typical format is `【%corp_name%】%main_name%/%alias%`: once the format uses `%alias%`, the activation page shows an optional alias field (up to 32 characters) that members fill in themselves; saving it updates the voice nickname right away. When a member has no alias, the alias and the separator before it are dropped |
| Sync Alts | on | Sends every character of the SeAT account (main first, 20 at most) |
| Kick Mode | Kick | What happens when a linked member matches no set any more: *demote to guest*, *kick* or *kick and ban* |
| Sync Blacklist | off | Adds a **Blacklist** set, see below |
| Removal Guard | 20 % | If more than this share of linked members (and more than 5 people) would lose access in one policy run, which usually means an ESI outage or a deleted access rule, nobody is demoted, kicked or banned in that run and an error is written to **Connector → Logs**; everyone else is still synced. Only members linked to SeAT count. `0` turns it off |

The driver card on **Connector → Settings** shows the same fields and saves to the same place, but it can only render text boxes and check boxes. Use **RallyVox → Settings** for the drop-down, the masked token and the connection test.

### Sets

| Set | Meaning |
| --- | --- |
| `group:<id>` | An access group. A member keeps **every** group they match, so one person can hold several |
| `role:member` | Member |
| `role:vip` | VIP |
| `role:ca:<channel>` | Channel admin of a top-level channel |
| `role:ca2:<channel>` | Sub-channel admin of a second-level channel |
| `blacklist` | Only when *Sync Blacklist* is on |

When a member matches several `role:*` sets the highest wins (`ca` > `ca2` > `vip` > `member`). A member who only matches `group:*` sets becomes a member.

Before each sync the driver checks `role:ca:*` and `role:ca2:*` against the current channels. If the channel was deleted, or a `ca` set points at a second-level channel (or a `ca2` set at a top-level one), that set counts as `role:member` and a warning is logged: the member keeps access and the rest of their sync goes through. `group:*` sets are checked against the current access groups the same way: a deleted group is left out (a member who only matched that group stays a member). Fix or remove the rule in Access Management, then click **Update Sets**.

Channel owners and top-level admins are protected by RallyVox: the driver refreshes their nickname, characters and access groups, but never changes their role, signs them in or removes them.

### Blacklist

With *Sync Blacklist* on, run **Update Sets** again and map hostile users, roles, corporations or alliances to the **Blacklist** set. A linked member who matches it is kicked and banned on the next run; someone who has never joined is pre-banned on every character the moment they try. RallyVox refuses to sync a banned character again, so the scheduled job cannot bring them back.

### Schedule

SeAT Connector schedules `seat-connector:sync:sets` daily and `seat-connector:apply:policies` hourly. Each policy run sends every linked member in batches of up to 100 (smaller when members have many alts), so 500 members take about 5 requests, plus one request to check channels and access groups. Corporation, squad and role changes are applied as soon as SeAT sees them, without waiting for the hourly run.

## Director tools

The **RallyVox** menu appears for anyone holding one of these SeAT permissions (grant them under **Settings → Access Management**):

| Permission | Page |
| --- | --- |
| `rallyvox.reports` | **Voice Activity** – total and 7-day voice time, activity flag, level, current channel, with a *No voice in 7 days* filter. **Roll Call (PAP)** – a live snapshot of who is in a channel, with copy and CSV export |
| `rallyvox.audit` | **Shared Devices** – voice accounts that used the same device. Needs a token with `audit:read` |
| `rallyvox.alerts` | **Fleet Alert** – title, note, rally channel, start time, level, audience, optional webhook push |

Nothing on these pages is stored in SeAT.

## Rolling out step by step

SeAT Connector treats each driver separately: identities, sets and access rules of your other drivers are not touched by this plugin. A low-risk rollout:

1. **Install and connect.** Nothing else changes yet.
2. **Pilot group.** Set Kick Mode to *Demote to guest* and map one squad or a few volunteers to `role:member` for a week.
3. **Widen.** Map the corporation, add access groups for restricted channels, run a few fleets with roll call on RallyVox.
4. **Enforce.** Announce the date, change Kick Mode to *Kick*, turn on *Sync Blacklist* if you use it.

To roll back at any point, delete the RallyVox access rules, or choose the `rallyvox` driver on **Connector → Settings** and click **Reset Everybody**. In *Demote to guest* mode nobody is deleted, so restoring the rules restores access. Both take access from everyone at once, so set Removal Guard to `0` first, or the guard holds the run.

## Troubleshooting

| Symptom | Cause |
| --- | --- |
| *The Bot Token is missing, invalid or revoked* | The token was revoked or copied incompletely. Create a new one |
| *The Bot Token does not have the required scope* | Create a token with the scopes listed above; scopes cannot be edited afterwards |
| A member sees *does not match any RallyVox access rule* | No rule in Access Management matches them, or strict mode is on and one of their characters has an invalid ESI token |
| A member sees the *protected* message | Their voice account is a channel owner or top-level admin. They sign in to RallyVox directly |
| New access groups or channels do not appear | Click **Update Sets** |
| The log says *Removal guard: … would lose access in this run* | Too many members lost every set at once. Check ESI and the access rules; if the change is intended, raise or turn off Removal Guard and run **Sync. Users** |
| The log says *Set role:ca:… no longer matches a RallyVox channel* | The channel of that rule was deleted or is at the wrong level. Fix or remove the rule, then click **Update Sets** |
| The log says *Set group:… no longer matches a RallyVox access group* | That access group was deleted in RallyVox. Remove the rule, then click **Update Sets** |

Driver events are written to **Connector → Logs**.

## Development

```bash
composer install
vendor/bin/phpunit
```

The tests use Guzzle's mock handler as HTTP transport and run SeAT Connector's own policy code against the driver.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
