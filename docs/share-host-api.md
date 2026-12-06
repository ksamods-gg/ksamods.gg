# ksamods.gg share host API

How a client such as Borea shares a vehicle or a save through ksamods.gg, the first share host of
[RFC 0094](https://github.com/KSAModding/content-manager-design/blob/main/rfcs/0094-share-host.md).
The API follows rules 15 and 16 of
[spec/share-host.md](https://github.com/KSAModding/content-manager-design/blob/main/spec/share-host.md),
so code written against this page should work with any other share host too.

**Status:** live at the address below. ksamods is registered in `hosts.toml`, and listing pull
requests go to `KSAModding/content-index`.

The desktop app has an API of its own beside this one, for ratings, follows, notifications,
instances, packs and crash hints: see [The desktop app's API](#the-desktop-apps-api). It signs in
the same way.

## Base URL

```
https://ksamods.gg/api/share/v1/
```

All paths below are relative to it. Once registered, take the base URL from `api` of the host's
table in `hosts.toml`, which the snapshot embeds as `hosts` (RFC 0104), rather than hard-coding it.

## The flow

1. **Sign in** once with the device authorization grant (RFC 8628). The player approves your client
   on ksamods.gg in their browser, and you get a bearer token. You never see a password.
2. **Upload** the archive with its dependency list. The host checks it and answers with the result
   of every check, a proposed version and the listing text to show the player.
3. **Publish** the upload, with the version the player confirmed and, for a new listing, its fields.
   The host stores the release and, when needed, opens the listing pull request on the index.

## 1. Sign in

### Start: `POST oauth/device_authorization`

Form-encoded (`application/x-www-form-urlencoded`).

| Field       | Value                                                                          |
| ----------- | ------------------------------------------------------------------------------ |
| `client_id` | Your client's name, such as `borea`: 1 to 64 letters, digits, `.`, `_` or `-`. |

There is no registration and no client secret: every client is a public client (rule 15), and the
player sees your `client_id` when approving.

```http
POST /api/share/v1/oauth/device_authorization
Content-Type: application/x-www-form-urlencoded

client_id=borea
```

`200`:

```json
{
    "device_code": "def502…",
    "user_code": "BHKMQRST",
    "verification_uri": "https://ksamods.gg/oauth/device",
    "verification_uri_complete": "https://ksamods.gg/oauth/device?user_code=BHKMQRST",
    "expires_in": 600,
    "interval": 5
}
```

Show the player `user_code` and open `verification_uri_complete` in their browser (or show
`verification_uri` for them to type the code into). The code is 8 letters from
`BCDFGHJKLMNPQRSTVWXZ` and lasts 10 minutes. The player signs in to ksamods.gg with GitHub or
Discord if they are not already, checks the code and approves.

Approving also records the player's consent that what they publish goes into the public index,
which keeps its history. The approval page tells them so; your client does not need its own notice.

### Poll: `POST oauth/token`

Form-encoded. Poll every `interval` seconds (5) until the player answers.

| Field         | Value                                          |
| ------------- | ---------------------------------------------- |
| `grant_type`  | `urn:ietf:params:oauth:grant-type:device_code` |
| `device_code` | From the start answer.                         |
| `client_id`   | The same name as at the start.                 |

While waiting, the answer is `400` with RFC 8628's errors:

| `error`                 | Meaning                                             |
| ----------------------- | --------------------------------------------------- |
| `authorization_pending` | The player has not answered yet. Keep polling.      |
| `slow_down`             | You polled too fast. Add 5 seconds to the interval. |
| `access_denied`         | The player denied your client. Stop.                |
| `expired_token`         | The 10 minutes ran out. Start again.                |

When the player approves, `200`:

```json
{
    "token_type": "Bearer",
    "expires_in": 7776000,
    "access_token": "eyJ0eXAi…",
    "refresh_token": "def502…"
}
```

The access token lasts 90 days, the refresh token 180 days. Store both like a password.

### Refresh: `POST oauth/token`

| Field           | Value                        |
| --------------- | ---------------------------- |
| `grant_type`    | `refresh_token`              |
| `refresh_token` | The last one you received.   |
| `client_id`     | The same name as at sign-in. |

The answer has the same shape, with a new refresh token; the old one stops working. When refreshing
fails, sign in again.

Send the access token on every request below:

```http
Authorization: Bearer eyJ0eXAi…
Accept: application/json
```

## 2. Upload: `POST uploads`

`multipart/form-data`.

| Field          | Required | Value                                                                                                    |
| -------------- | -------- | -------------------------------------------------------------------------------------------------------- |
| `archive`      | yes      | The `.zip`, as a file part.                                                                              |
| `dependencies` | no       | RFC 0085's dependency list as TOML, see below. Empty or absent means none.                               |
| `listing`      | no       | The id of an existing listing the player owns, to publish a new version of it. Absent for a new listing. |

### The archive

The folder the game wrote, zipped (RFC 0085). Either the folder itself at the top of the zip, or its
files at the top:

```text
Example Rover/
  meta.toml
  vehicle.xml        (a vehicle; a save has universe.xml)
```

- `meta.toml` must parse, its `name` must follow the game's name rule, and a top-level folder must
  be named exactly after `name`.
- `version` in `meta.toml` must be the full game build, such as `2026.10.10.5554`. It becomes the
  release's `game_min`.
- The game file must be well-formed XML. Exactly one of `vehicle.xml` and `universe.xml`.
- At most 10 MB for a vehicle and 100 MB for a save (`max_bytes` in `hosts.toml`).
- No absolute paths, `..`, backslashes or symlinks.
- No other vehicle or save of the same type may already install into a folder with the same name,
  compared without case. When it does, ask the player to save under another name.

The name rule's test cases are `schemas/save-names.json` in content-index; check names with them
before uploading to save the player a round trip.

### The dependency list

The `[[dependencies]]` tables your client already builds for RFC 0085:

```toml
[[dependencies]]
id = "ExamplePartsMod"
kind = "required"
min = "1.4.0"

[[dependencies]]
id = "BetterWheels"
kind = "recommends"
```

`kind` is `required`, `optional`, `recommends`, `suggests` or `conflict`; `min` and `max` are
optional version bounds, and `any_of` is accepted as in RFC 0031. A listed `id` must be a `mod`; an
id the index does not list is accepted.

### The answer

`201`:

```json
{
    "upload": "01jb2v6k8m3q9x4t7y5z0w1r2s",
    "type": "vehicle",
    "checks": [
        {
            "name": "archive",
            "passed": true,
            "message": "A zip archive with safe paths."
        },
        {
            "name": "root",
            "passed": true,
            "message": "meta.toml and the game file are in the folder Example Rover."
        },
        {
            "name": "type",
            "passed": true,
            "message": "A vehicle, with its vehicle.xml."
        },
        { "name": "size", "passed": true, "message": "The archive is 0.1 MB." },
        { "name": "meta.toml", "passed": true, "message": "meta.toml parses." },
        {
            "name": "name",
            "passed": true,
            "message": "The name \"Example Rover\" follows the game's name rule."
        },
        {
            "name": "version",
            "passed": true,
            "message": "Written by game build 2026.10.10.5554, the lowest build a player needs."
        },
        {
            "name": "game file",
            "passed": true,
            "message": "vehicle.xml is well-formed XML."
        },
        {
            "name": "folder",
            "passed": true,
            "message": "No other vehicle installs as \"Example Rover\"."
        }
    ],
    "version": "1.0.0",
    "listing": "type = \"vehicle\"\n\n[[dependencies]]\nid = \"ExamplePartsMod\"\nkind = \"required\"\nmin = \"1.4.0\"\n",
    "expires": "2026-10-27T14:03:11Z"
}
```

| Field     | Meaning                                                                                                                              |
| --------- | ------------------------------------------------------------------------------------------------------------------------------------ |
| `upload`  | The id to publish with.                                                                                                              |
| `type`    | `vehicle` or `save`, from the archive.                                                                                               |
| `checks`  | One entry per check, in order. Show the messages. Check names may be added later.                                                    |
| `version` | The proposed version: `1.0.0` for a new listing, otherwise the next minor version.                                                   |
| `listing` | The listing text (TOML) to show the player: the whole document for a new version, and the part the upload decides for a new listing. |
| `expires` | When an unpublished upload is discarded (48 hours).                                                                                  |

## 3. Publish: `POST uploads/{upload}/publish`

JSON.

| Field     | Required | Value                                                                                                                         |
| --------- | -------- | ----------------------------------------------------------------------------------------------------------------------------- |
| `version` | yes      | SemVer with three numbers, such as `1.0.0` or `1.1.0-beta.1`. Never one the listing had before, also one that was taken down. |
| `status`  | no       | `stable` (default), `testing` or `dev`.                                                                                       |

For a **new listing**, also:

| Field         | Required | Value                                                                                                                                                                             |
| ------------- | -------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `id`          | yes      | 1 to 64 ASCII letters, digits, `.`, `_` or `-`, starting and ending with a letter or digit, such as `ExampleRover`. It never changes, and it shares one namespace with every mod. |
| `name`        | yes      | The display name.                                                                                                                                                                 |
| `authors`     | yes      | A list of names, or one comma-separated string.                                                                                                                                   |
| `abstract`    | yes      | One sentence, at most 300 characters.                                                                                                                                             |
| `license`     | yes      | An SPDX expression, such as `CC-BY-4.0`.                                                                                                                                          |
| `description` | no       | Longer text.                                                                                                                                                                      |
| `tags`        | no       | A list, or a comma-separated string, of lowercase words joined by `-`, such as `rover`.                                                                                           |

```http
POST /api/share/v1/uploads/01jb2v6k8m3q9x4t7y5z0w1r2s/publish
Content-Type: application/json

{
  "version": "1.0.0",
  "status": "stable",
  "id": "ExampleRover",
  "name": "Example Rover",
  "authors": ["Maxi"],
  "abstract": "A six-wheel rover for the Moon.",
  "license": "CC-BY-4.0",
  "tags": ["rover"]
}
```

`201`:

```json
{
    "id": "ExampleRover",
    "type": "vehicle",
    "version": "1.0.0",
    "pull_request": "https://github.com/KSAModding/content-index/pull/123",
    "page": "https://ksamods.gg/vehicles/ExampleRover"
}
```

`page` is the listing's public page on ksamods.gg, to link the player to. Other share hosts may leave
it out, so treat it as optional.

`pull_request` is the listing pull request when publishing opened or updated one: always for a new
listing, and for a new version only when its dependency list changed. It is `null` for a new
version with the same dependencies, which the index picks up from the release list by itself. It
can also be `null` when GitHub was unreachable; the host then retries in the background, and the
release is published regardless.

Every release is also mirrored to the Internet Archive (rule 19). The upload runs in the background
after this answer, and the copy joins the release list entry once archive.org serves it, which takes
from seconds to a few minutes; the watcher appends it then.

The release is downloadable from ksamods.gg as soon as this answer arrives. The listing appears in
the index once its pull request merges (it merges by itself when its checks pass), and a new version
once the watcher sees it.

The listing's page is `https://ksamods.gg/vehicles/{id}` or `https://ksamods.gg/saves/{id}`, as
`page` gives it.

## 4. Screenshots: `listings/{type}/{id}/images`

A listing has up to 6 screenshots. The host converts each to WebP, fitting 1920 pixels, and puts it
in the listing document as an RFC 0058 description image, so every client shows them. The first is
the cover, and its square middle becomes the listing's icon. Each change goes to the index by pull
request, as an edit to the listing. `{type}` is `vehicle` or `save`; only the listing's owner may
use these.

| Request                                      | Body                                | Answer                 |
| -------------------------------------------- | ----------------------------------- | ---------------------- |
| `GET listings/{type}/{id}/images`            |                                     | `200`, the screenshots |
| `POST listings/{type}/{id}/images`           | `multipart/form-data`, file `image` | `201`, the screenshots |
| `DELETE listings/{type}/{id}/images/{image}` |                                     | `204`                  |

The screenshots, cover first:

```json
{
    "images": [
        {
            "id": 12,
            "url": "https://ksamods-share.fsn1.your-objectstorage.com/images/vehicle/ExampleRover/Xk3….webp",
            "width": 1920,
            "height": 1080,
            "cover": true
        }
    ]
}
```

A screenshot is a PNG, JPEG or WebP of at most 10 MB. A seventh, or one that is not an image,
answers `422 invalid_request`; a larger one `413 too_large`. Choosing another cover is on the
website for now.

## 5. The listing: `listings/{type}/{id}`

The same as **Edit the listing** and **Take down** on the listing's page, for its owner.

### Change its text: `PATCH listings/{type}/{id}`

JSON with any of `name`, `abstract`, `description`, `license` and `tags`, under the rules of a new
listing; a field left out stays as it is. The change goes to the index by pull request, or joins
the listing's open one.

```json
{
    "abstract": "A sturdier six-wheel rover for the Moon.",
    "tags": ["rover", "moon"]
}
```

`200`:

```json
{
    "id": "ExampleRover",
    "type": "vehicle",
    "pull_request": "https://github.com/KSAModding/content-index/pull/130",
    "page": "https://ksamods.gg/vehicles/ExampleRover"
}
```

`pull_request` is `null` when GitHub could not be reached; the host retries in the background.

### Take a version down: `POST listings/{type}/{id}/releases/{version}/take-down`

No body. The version's download answers `410 Gone`, it leaves the release list, and its archive and
Internet Archive copy are deleted. This cannot be undone, and the version is never given out again:
ask the player to confirm first. An unknown version answers `404 invalid_request`.

`200`:

```json
{
    "id": "ExampleRover",
    "type": "vehicle",
    "version": "1.1.0",
    "taken_down": true
}
```

## Downloads

A release's `url` (`https://ksamods.gg/share/files/{type}/{id}/{version}`) redirects to the archive,
or answers `410 Gone` once the release was taken down. It sets no cookies and may be cached for 10
minutes, so fetching many of them, such as small vehicles for thumbnails, is cheap; a takedown can
take up to 10 minutes to show there.

Fetching a release's `url` does not count as a download, so thumbnails and retries don't inflate
the count. When a player installs a listing, report it:

```http
POST /api/share/v1/listings/{type}/{id}/downloads
```

No sign-in. The body is optional: `{ "version": "1.0.0" }` says which version was installed; without
it, or for a version that is not up, the newest release still up gets the download. It answers
`204 No Content`, or `404` for a listing with no release still up. A player counts once a day per
listing (by IP address, an IPv6 address by its /64), however often this is called, so report every
install and leave deduplication to the host. The count shows on the listing's page and orders "Most
downloaded".

The counts are also published, signed, in the listing's release list
(`{data}releases/{type}/{id}.json`), so the index and clients can show and sort by them like mod
downloads:

```json
"downloads": { "total": 12, "versions": { "1.0.0": 12 }, "updated": "2026-11-02T20:00:00Z" }
```

`total` counts every download of the listing, including versions taken down since; `versions` has
each version in the list. Counts only go up. The host rewrites a list whose total changed every six
hours (at 00:10, 06:10, 12:10 and 18:10 UTC), and whenever the list changes for another reason; the
listing's page on ksamods.gg shows the count live.

## Errors

Every error is JSON with a 4xx or 5xx status (rule 16):

```json
{ "error": "invalid_archive", "message": "The name in meta.toml must be …", "checks": [ … ] }
```

Show `message` to the player; it is written for them. For a code you do not know, show `message`.

| `error`             | Status   | When                                                                                                                                   | Extra members              |
| ------------------- | -------- | -------------------------------------------------------------------------------------------------------------------------------------- | -------------------------- |
| `unauthorized`      | 401      | No token, or it expired. Refresh, or sign in again.                                                                                    |                            |
| `invalid_request`   | 400, 422 | A missing or malformed field, such as no `archive`, a dependency list that is not valid TOML, or a listing field that breaks its rule. | `errors` on 422, per field |
| `type_not_accepted` | 415      | The archive's type is not one the host takes.                                                                                          | `checks`                   |
| `too_large`         | 413      | The archive is larger than `max_bytes` for its type.                                                                                   | `checks`                   |
| `invalid_archive`   | 422      | A check failed.                                                                                                                        | `checks`                   |
| `id_taken`          | 409      | The id is in the index, in an open pull request, or on the host, compared without case.                                                |                            |
| `version_taken`     | 409      | The listing already had that version.                                                                                                  |                            |
| `not_owner`         | 403, 404 | The player does not own `listing` (404 when no such listing exists), or the upload belongs to another account.                         |                            |
| `rate_limited`      | 429      | Too many new listings today (5 per account), or too many requests. Wait `retry_after` seconds.                                         | `retry_after`              |
| `upload_expired`    | 410, 404 | The upload is past `expires`, already published, or unknown. Upload again.                                                             |                            |
| `forbidden`         | 403      | The player may not do this, such as publish a pack without GitHub connected.                                                           |                            |
| `not_found`         | 404      | No such mod, listing, instance or path.                                                                                                |                            |

The sign-in endpoints answer with OAuth's own errors (`error` and `error_description`), as above.

## Limits

| What                  | Limit                                                     |
| --------------------- | --------------------------------------------------------- |
| Sign-in requests      | 30 a minute per IP address (polling every 5 seconds fits) |
| Uploads and publishes | 30 an hour per account                                    |
| New listings          | 5 a day per account (`new_listings_per_day`)              |
| Archive size          | 10 MB for a vehicle, 100 MB for a save                    |
| Screenshots           | 6 per listing, 10 MB each before conversion               |
| Unpublished uploads   | Discarded after 48 hours                                  |

## Trying it

Start a sign-in from a terminal:

```sh
curl -X POST https://ksamods.gg/api/share/v1/oauth/device_authorization -d client_id=borea-dev
```

Open `verification_uri_complete`, approve, then fetch the token:

```sh
curl -X POST https://ksamods.gg/api/share/v1/oauth/token \
  -d grant_type=urn:ietf:params:oauth:grant-type:device_code \
  -d client_id=borea-dev -d device_code=<device_code>
```

Upload and publish:

```sh
curl https://ksamods.gg/api/share/v1/uploads \
  -H "Authorization: Bearer <access_token>" -H "Accept: application/json" \
  -F archive=@"Example Rover.zip" \
  -F dependencies=$'[[dependencies]]\nid = "ExamplePartsMod"\nkind = "required"\nmin = "1.4.0"'

curl https://ksamods.gg/api/share/v1/uploads/<upload>/publish \
  -H "Authorization: Bearer <access_token>" -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -d '{"version":"1.0.0","id":"ExampleRover","name":"Example Rover","authors":["Maxi"],"abstract":"A six-wheel rover for the Moon.","license":"CC-BY-4.0"}'
```

A published listing goes to the real index, and its pull request merges by itself once its checks
pass, so test with a listing you mean to keep. A test listing that has not reached the index yet can
still be deleted: ask SafeShows. Questions and problems go to SafeShows on the KSAModding Discord.

## The desktop app's API

The ksamods desktop app has an API of its own, beside the share host's:

```
https://ksamods.gg/api/app/v1/
```

Paths in this section are relative to it. It is ksamods.gg's own API, not part of the share host
rules, so other share hosts do not have it.

**Signing in** works as in [1. Sign in](#1-sign-in): the same device flow at the share host's
`oauth/` endpoints, with any `client_id`, gives a bearer token that works here too. Endpoints marked
"no" need no token. The player sees the app's sign-in under Settings → Sessions → Signed-in apps,
and can sign it out there; the next request then answers `401`.

Requests and answers are JSON, except the pack icon (multipart, below). Send
`Accept: application/json`.

| Endpoint                        | Sign-in | Does                                                          |
| ------------------------------- | ------- | ------------------------------------------------------------- |
| `GET ratings`                   | no      | Every rated mod's average and count                           |
| `POST crash-hints`              | no      | Notes that a launch failed and which mod the app blamed       |
| `GET me`                        | yes     | The signed-in player                                          |
| `GET reviews`                   | yes     | The player's own ratings and reviews                          |
| `PUT reviews/{id}`              | yes     | Rates a mod, with an optional review                          |
| `DELETE reviews/{id}`           | yes     | Removes the player's rating and review of a mod               |
| `GET follows`                   | yes     | What the player follows                                       |
| `PUT follows/{kind}/{id}`       | yes     | Follows a mod, vehicle or save                                |
| `DELETE follows/{kind}/{id}`    | yes     | Stops following it                                            |
| `GET notifications`             | yes     | The player's 50 newest notifications                          |
| `POST notifications/read`       | yes     | Marks them all read                                           |
| `GET instances`                 | yes     | The instances kept on the account, without their contents     |
| `GET instances/{name}`          | yes     | One instance, with its contents                               |
| `PUT instances/{name}`          | yes     | Keeps an instance, replacing one with that name               |
| `DELETE instances/{name}`       | yes     | Removes it from the account                                   |
| `POST instances/{name}/share`   | yes     | Shares it: a public page, and an id other apps set it up from |
| `DELETE instances/{name}/share` | yes     | Stops sharing it                                              |
| `GET shared-instances/{id}`     | no      | A shared instance, to set up                                  |
| `GET realtime`                  | yes     | Where to listen for the player's notifications as they happen |
| `POST broadcasting/auth`        | yes     | Authorizes listening on the player's private channel          |
| `POST packs`                    | yes     | Publishes a mod pack, or its next version                     |

### Ratings: `GET ratings`

Every mod with at least one rating, by mod id, as the site shows them:

```json
{ "DeltaVMap": { "average": 4.5, "count": 2 } }
```

### Crash hints: `POST crash-hints`

When a launch fails and the app blames a mod, it can say so. Nothing about the player is sent or
kept: only the mod, its version, the game's version and the other mods that were on.

| Field          | Required | Value                                                                   |
| -------------- | -------- | ----------------------------------------------------------------------- |
| `mod`          | yes      | The blamed mod's id. `404` when the index does not list it.             |
| `version`      | yes      | Its version.                                                            |
| `game_version` | no       | The game's version, such as `2026.11.10.5801`.                          |
| `alongside`    | yes      | The other mods that were on, as `id@version`, up to 300; `[]` for none. |

Answers `204`. The mod's authors see the counts, and which mods were on most often, on their
My mods page. Hints are kept 90 days. At most 20 an hour per IP address.

### The player: `GET me`

```json
{ "name": "SafeShows", "can_publish_packs": true }
```

`can_publish_packs` is `false` until the player connects GitHub on ksamods.gg with access to public
repositories, which [publishing a pack](#packs-post-packs) needs.

### Reviews: `reviews`

`GET reviews` answers the player's own, by mod id:

```json
{ "DeltaVMap": { "rating": 5, "body": "Plans every transfer for me." } }
```

`PUT reviews/{id}` takes `rating` (1 to 5, required) and `body` (up to 2,000 characters, optional),
replaces the player's earlier one, and answers with it. It answers `404` for a mod the index does
not list. `DELETE reviews/{id}` answers `204`, also when there was none.

### Follows: `follows`

`GET follows` answers a list, oldest first:

```json
[
    { "kind": "mod", "id": "DeltaVMap" },
    { "kind": "vehicle", "id": "Multirocket" }
]
```

`kind` is `mod`, `vehicle` or `save`. `PUT follows/{kind}/{id}` and `DELETE follows/{kind}/{id}`
answer `204`, also when nothing changed. A followed listing's new releases arrive as notifications.

### Notifications: `notifications`

`GET notifications` answers the player's 50 newest, newest first, as in the bell on the site:

```json
[
    {
        "id": "9d2f…",
        "data": {
            "kind": "release",
            "subject": { "name": "DeltaVMap", "icon": null },
            "version": "1.2.7",
            "url": "https://ksamods.gg/mods/DeltaVMap"
        },
        "read": false,
        "created_at": "2026-12-06T12:00:00+00:00",
        "url": "https://ksamods.gg/notifications/9d2f…"
    }
]
```

`data.kind` says what happened: `release` (of something the player follows), `reply`,
`review_reply` or `mention` (about a comment: its `actor`, `mod` and an `excerpt`), or `share_merged`,
`share_closed`, `share_mirrored` or `share_taken_down` (about the player's own vehicle or save). The
other members depend on the kind, so show what you know and link the rest. `url` opens the notification on the
site and marks it read. `POST notifications/read` marks every one read and answers `204`.

### Instances: `instances/{name}`

An instance kept on the account can be set up again on another computer. The host stores its
contents exactly as the app sends them and does not read them, except that Settings → Desktop
instances on the site counts the entries of `mods` (and those with `"enabled": false`) and shows
`loader`, as a string or as `{ "id": … }`.

`{name}` is the instance's name, 1 to 100 characters without `/`, percent-encoded in the path.

`GET instances` answers the names, without contents:

```json
[
    {
        "name": "My Career",
        "updated_at": "2026-12-06T12:00:00+00:00",
        "shared": null
    }
]
```

`GET instances/{name}` answers one with its contents, or `404`:

```json
{ "name": "My Career", "updated_at": "2026-12-06T12:00:00+00:00", "data": { "mods": [ … ] } }
```

`PUT instances/{name}` takes `data`: the instance as a JSON object, **sent as a string**, so it comes
back exactly as it went in (an empty object stays `{}`). It replaces the instance with that name,
and answers its `name` and `updated_at`.

```json
{
    "data": "{\"mods\":[{\"id\":\"DeltaVMap\",\"version\":\"1.2.6\"}],\"loader\":{\"id\":\"StarMap\"}}"
}
```

`data` is at most 512 KB, and an account keeps at most 50 instances; past either, it answers `422`.
`DELETE instances/{name}` answers `204`, also when there was none. The player can also see and
delete kept instances on the site, under Settings → Desktop instances.

### Sharing an instance: `instances/{name}/share`

`POST instances/{name}/share` shares a kept instance and answers its id, 24 letters and digits,
and its public page:

```json
{ "id": "k3Xq…", "url": "https://ksamods.gg/instances/k3Xq…" }
```

Sharing it again answers the same id; keep it first with `PUT instances/{name}` so the shared copy
is current. `GET instances` gives each kept instance's id under `shared`, or `null`.
`DELETE instances/{name}/share` stops sharing and answers `204`: the id and its page stop working,
and sharing again makes a new id. The player can also share and stop sharing on the site.

`GET shared-instances/{id}`, with no sign-in, answers a shared instance for any player's app to set
up, or `404` once it is no longer shared:

```json
{
    "name": "My Career",
    "owner": "SafeShows",
    "updated_at": "2026-12-06T12:00:00+00:00",
    "url": "https://ksamods.gg/instances/k3Xq…",
    "data": { "format": 1, "mods": { … }, "loader": { … }, "profiles": { … } }
}
```

`owner` is the owner's display name. `data` is the kept instance without `settings` and
`launch_args`, which stay with its owner. The public page and `ksamods://instance/{id}` links name
the same id.

### Live notifications: `realtime`

The site's bell updates as notifications arrive, over Reverb (the Pusher protocol). The app can
listen on the same channel instead of polling `GET notifications`. `GET realtime` says where:

```json
{
    "key": "…",
    "host": "ws.ksamods.gg",
    "port": 443,
    "scheme": "https",
    "auth_endpoint": "https://ksamods.gg/api/app/v1/broadcasting/auth",
    "channel": "private-App.Models.User.42",
    "event": "Illuminate\Notifications\Events\BroadcastNotificationCreated"
}
```

Connect to `wss://{host}:{port}/app/{key}?protocol=7`, and when `pusher:connection_established`
gives the `socket_id`, post `socket_id` and `channel_name` to `auth_endpoint` with the bearer
token. It answers `{ "auth": … }` to subscribe with, and `403` for any other player's channel.
Each `event` on the channel carries one notification: the members of its `data` in
`GET notifications`, with its `id` and `type`. Events sent while the app was not connected are not
sent again, so fetch `GET notifications` after connecting and after every reconnect.

### Packs: `POST packs`

Publishes a mod pack as the site's pack form does: the same fields and checks, and a pull request
on the index opened from the player's GitHub account. The first version makes that account the
pack's owner, and later versions from it merge by themselves.

| Field         | Required     | Value                                                                                                                                    |
| ------------- | ------------ | ---------------------------------------------------------------------------------------------------------------------------------------- |
| `id`          | new pack     | 1 to 64 ASCII letters, digits, `.`, `_` or `-`, free among mods and packs, without case.                                                 |
| `of`          | next version | The pack's id, instead of `id`. Only its owner's account may publish it.                                                                 |
| `version`     | yes          | Three numbers, such as `1.0.0`; for a next version, higher than the pack's newest.                                                       |
| `name`        | yes          | Up to 100 characters.                                                                                                                    |
| `authors`     | yes          | Display names, separated by commas.                                                                                                      |
| `abstract`    | yes          | One sentence, up to 300 characters.                                                                                                      |
| `description` | no           | Markdown.                                                                                                                                |
| `changelog`   | no           | Markdown, for a next version.                                                                                                            |
| `license`     | yes          | An SPDX expression, such as `MIT`.                                                                                                       |
| `tags`        | no           | A list of the index's mod tags.                                                                                                          |
| `forums`      | yes          | The pack's thread on forums.ahwoo.com.                                                                                                   |
| `repository`  | no           | An https URL.                                                                                                                            |
| `game_min`    | no           | One of the index's game versions.                                                                                                        |
| `icon`        | no           | A PNG, JPEG or WebP file of at least 256 pixels, up to 10 MB; send the request as multipart. Without one, a next version keeps its icon. |
| `mods`        | yes          | A list of `{ "id": …, "version": … }`, 1 to 100.                                                                                         |

The pinned mods must pass the index's own pack rules: each a listed mod at a release the index has
stamped and not yanked, every `required` dependency pinned within its bounds (one member of an
`any_of` is enough), and no `conflict` between them. The app has to pin missing dependencies itself;
the site's form adds them for the player.

Answers `201` with the pull request:

```json
{ "pull_request": "https://github.com/KSAModding/content-index/pull/123" }
```

It answers `403` while `me` says `can_publish_packs: false`, and `422` with `errors` per field when a
check fails, the pack rules in the index's own words under `errors.mods`, such as
`"mods[0]: 'Alpha' 1.0.0 requires 'Beta' 1.0.0 or newer, and the pack does not pin it"`. When GitHub
refuses the pull request, it answers `422` with its reason under `errors.pull_request`. Counts with
uploads and publishes, at 30 an hour per account.

### Errors and limits

Errors are JSON as in [Errors](#errors): `401` `unauthorized`, `422` `invalid_request` with
`errors` per field, `429` `rate_limited` with `retry_after`, `403` `forbidden` and `404` `not_found`.

| What        | Limit                                                  |
| ----------- | ------------------------------------------------------ |
| Requests    | 60 a minute per account, or per IP address without one |
| Crash hints | 20 an hour per IP address                              |
| Packs       | 30 an hour per account, with uploads and publishes     |
| Instances   | 50 per account, 512 KB each                            |
