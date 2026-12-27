# Reelflux mobile

An Expo (SDK 58) app for iOS and Android. It shows the same catalog, player and history as
[reelflux.nanika.moe](https://reelflux.nanika.moe).

| Home | Player | Episodes |
| --- | --- | --- |
| <img src="docs/screenshots/home.jpg" width="260" alt="Home screen with Continue Watching and a featured drama"> | <img src="docs/screenshots/player.jpg" width="260" alt="Vertical video player with its controls"> | <img src="docs/screenshots/episodes.jpg" width="260" alt="Series description and episode grid"> |

| Search | Archive | Account |
| --- | --- | --- |
| <img src="docs/screenshots/search.jpg" width="260" alt="Search results for the word king"> | <img src="docs/screenshots/archive.jpg" width="260" alt="Archive with three dramas"> | <img src="docs/screenshots/account.jpg" width="260" alt="Account screen with the app version and Sign out"> |

## Install

- **Android:** [Reelflux.apk](https://github.com/nanika-moe/reelflux-mobile/releases/latest/download/Reelflux.apk)
- **iPhone:** [ipa.kapadiya.net](https://ipa.kapadiya.net), for registered devices only.

## Run it

`bun install`, then `bun run ios` builds the app and opens it. After that, `bun start` is enough. Expo Go
cannot run the app, because `modules/stream-server` is native code.

To use another API, set `EXPO_PUBLIC_API_URL` in `.env.local`.

## How it works

- **API:** the app calls the reelflux API at `https://mobile-api.nanika.moe`, a Worker in `nanika-relay`
  (`mobile/index.ts`). The Worker allows only the paths in its `ROUTES`. Add a new call there first.
- **Sign-in:** Google opens in the system browser on `reelflux.nanika.moe`. The site sends a one-time token
  to `reelflux://auth/callback`, and the app exchanges it for a session (PKCE, `reelflux/server/auth.ts`).
- **Streams:** the phone loads each upstream URL (`rawUrl`) itself, and never uses the proxies of the website.
  A native player cannot decrypt DramaBox files or ShortMax segments, or find the GoodShort key, so
  `modules/stream-server` does it on 127.0.0.1. ShortTV, StoryReel and Toonory refuse direct requests, so
  the app loads them from the CDN of the source site (`SITE_CDN` in `src/player/sources.ts`).
- **Keys:** the app holds no stream keys. It gets them from `/api/dramabox-keys` and `/api/goodshort-key`,
  keeps them for one day, and gets them again after a source fails (`src/lib/streams.ts`).
- `src/lib` holds ports of the files in `reelflux/lib`. When the website changes one, change the copy.

## Updates without a new install

A push to `main` that changes the app sends an over-the-air update to the installed apps of the same
`version` (`.github/workflows/update.yml`, EAS Update, channel `production`, secret `EXPO_TOKEN`).
The app downloads it at the start and shows "Update ready". It uses the update after a restart.

- An update holds only JavaScript and pictures. If the native code changed since the release of this
  version, `scripts/same-native-code.sh` stops the workflow. Then make a new release.
- To undo a bad update: `bunx eas-cli update:rollback`.

## Release

1. Increase `version`, `ios.buildNumber` and `android.versionCode` in `app.json`.
2. Push the tag, for example `v2.0.0`. It must match `version`.

`.github/workflows/release.yml` builds both apps and publishes the release. A manual run only tests the
build. The APK is signed with the secrets `ANDROID_KEYSTORE_BASE64` and `ANDROID_KEYSTORE_PASSWORD`;
Android accepts an update only with the same key. The IPA is unsigned, and
[ipa-signer](https://github.com/vikas5914/ipa-signer) signs it. Do not attach a signed IPA here: it contains
the certificate name and the device ids.

## License

[MIT](LICENSE). The license does not cover the drama artwork in `docs/screenshots`, which belongs to its
owners.
