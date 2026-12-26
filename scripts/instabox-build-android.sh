#!/usr/bin/env bash
# Builds and signs dist/Reelflux.apk inside an ephemeral Instabox sandbox created from
# snapshot reelflux-android-sdk (which holds PHP, Composer, JDK, Android SDK, NDK, and CMake).
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
APK_PATH="$ROOT_DIR/dist/Reelflux.apk"

SNAPSHOT="${INSTABOX_ANDROID_SNAPSHOT:-reelflux-android-sdk}"
APP_VERSION="${NATIVEPHP_APP_VERSION:-1.0.0}"
APP_VERSION_CODE="${NATIVEPHP_APP_VERSION_CODE:-1}"
OTA_ENDPOINT="${NATIVEPHP_OTA_ENDPOINT:-https://ota.nanika.moe/reelflux-ota}"
ANDROID_KEY_ALIAS="${ANDROID_KEY_ALIAS:-reelflux}"
SHELL_BUILT_AT="${NATIVEPHP_OTA_SHELL_BUILT_AT:-$(date -u +%Y-%m-%dT%H:%M:%SZ)}"
SHELL_COMMIT="${NATIVEPHP_OTA_SHELL_COMMIT:-$(git -C "$ROOT_DIR" rev-parse HEAD 2>/dev/null || true)}"

if [ -z "${ANDROID_KEYSTORE_BASE64:-}" ]; then
  echo "ERROR: ANDROID_KEYSTORE_BASE64 is required." >&2
  exit 1
fi

if [ -z "${ANDROID_KEYSTORE_PASSWORD:-}" ]; then
  echo "ERROR: ANDROID_KEYSTORE_PASSWORD is required." >&2
  exit 1
fi

INSTABOX_CLI_PACKAGE="${INSTABOX_CLI_PACKAGE:-instabox@0.8.906}"
run_instabox() {
  if [ -n "${INSTABOX_BIN:-}" ]; then
    "$INSTABOX_BIN" "$@"
  elif command -v npx >/dev/null 2>&1; then
    npx --yes "$INSTABOX_CLI_PACKAGE" "$@"
  elif command -v instabox >/dev/null 2>&1; then
    instabox "$@"
  else
    echo "ERROR: Neither npx nor instabox CLI is available on PATH." >&2
    exit 1
  fi
}

BOX="reelflux-apk-${GITHUB_RUN_ID:-local}-$(date +%s)-$$"
trap 'run_instabox rm --yes "$BOX" >/dev/null 2>&1 || true' EXIT

echo "Creating ephemeral Instabox sandbox $BOX from snapshot $SNAPSHOT..."
run_instabox create \
  --name "$BOX" \
  --snapshot "$SNAPSHOT" \
  --delete-after 45m \
  --no-vault

echo "Streaming clean repository source to $BOX:/tmp/reelflux-src..."
COPYFILE_DISABLE=1 tar \
  --exclude='.git' \
  --exclude='vendor' \
  --exclude='node_modules' \
  --exclude='nativephp' \
  --exclude='dist' \
  --exclude='.env' \
  --exclude='.env.backup' \
  --exclude='.env.production' \
  --exclude='.ota/*.pem' \
  --exclude='.ota/*.jks' \
  --exclude='.ota/*.key' \
  --exclude='.ota/*.txt' \
  --exclude='storage/logs/*.log' \
  --exclude='storage/framework/cache/*' \
  --exclude='storage/framework/sessions/*' \
  --exclude='storage/framework/views/*' \
  --exclude='.DS_Store' \
  -czf - -C "$ROOT_DIR" . \
  | run_instabox ssh "$BOX" -- -T 'rm -rf /tmp/reelflux-src && mkdir -p /tmp/reelflux-src && tar -xzf - -C /tmp/reelflux-src'

echo "Uploading signing keystore securely to $BOX..."
printf '%s' "$ANDROID_KEYSTORE_BASE64" \
  | run_instabox ssh "$BOX" -- -T 'umask 077 && base64 -d > /tmp/reelflux-release.jks && chmod 600 /tmp/reelflux-release.jks'
printf '%s' "$ANDROID_KEYSTORE_PASSWORD" \
  | run_instabox ssh "$BOX" -- -T 'umask 077 && cat > /tmp/reelflux-keystore.pass && chmod 600 /tmp/reelflux-keystore.pass'

echo "Building and signing Reelflux $APP_VERSION (code $APP_VERSION_CODE) inside $BOX..."
run_instabox ssh "$BOX" -- -T bash -s -- \
  "$APP_VERSION" \
  "$APP_VERSION_CODE" \
  "$OTA_ENDPOINT" \
  "$ANDROID_KEY_ALIAS" \
  "$SHELL_BUILT_AT" \
  "$SHELL_COMMIT" <<'REMOTE_EOF'
set -euo pipefail

APP_VERSION="$1"
APP_VERSION_CODE="$2"
OTA_ENDPOINT="$3"
ANDROID_KEY_ALIAS="$4"
SHELL_BUILT_AT="$5"
SHELL_COMMIT="$6"

cleanup_remote() {
  rm -f /tmp/reelflux-release.jks /tmp/reelflux-keystore.pass /tmp/reelflux-aligned.apk /tmp/reelflux-certs.txt
}
trap cleanup_remote EXIT

# Load login profile environment from the snapshot (PATH, ANDROID_HOME, JAVA_HOME, PHP, Composer).
for profile in /etc/profile "$HOME/.profile" "$HOME/.bashrc"; do
  if [ -f "$profile" ]; then
    # shellcheck disable=SC1090
    set +u
    source "$profile" || true
    set -u
  fi
done

if [ -z "${ANDROID_HOME:-}" ]; then
  for candidate in "${ANDROID_SDK_ROOT:-}" /opt/android-sdk "$HOME/Android/Sdk" /usr/lib/android-sdk; do
    if [ -n "$candidate" ] && [ -d "$candidate" ]; then
      export ANDROID_HOME="$candidate"
      break
    fi
  done
fi

if [ -z "${ANDROID_HOME:-}" ] || [ ! -d "$ANDROID_HOME" ]; then
  echo "ERROR: ANDROID_HOME could not be located in the sandbox." >&2
  exit 1
fi
export ANDROID_SDK_ROOT="$ANDROID_HOME"
export PATH="$ANDROID_HOME/cmdline-tools/latest/bin:$ANDROID_HOME/platform-tools:$HOME/.local/bin:$PATH"

cd /tmp/reelflux-src

cp .env.example .env

set_env() {
  local key="$1"
  local value="$2"
  php -r '
    $path = $argv[1];
    $key = $argv[2];
    $value = $argv[3];
    $content = file_get_contents($path);
    $line = $key . "=" . $value;
    if (preg_match("/^" . preg_quote($key, "/") . "=.*$/m", $content)) {
      $content = preg_replace("/^" . preg_quote($key, "/") . "=.*$/m", str_replace(["\\", "$"], ["\\\\", "\\$"], $line), $content, 1);
    } else {
      $content = rtrim($content) . "\n" . $line . "\n";
    }
    file_put_contents($path, $content);
  ' /tmp/reelflux-src/.env "$key" "$value"
}

set_env APP_NAME '"Reelflux"'
set_env APP_ENV production
set_env APP_DEBUG false
set_env NATIVEPHP_APP_ID moe.nanika.reelflux
set_env NATIVEPHP_APP_VERSION "\"$APP_VERSION\""
set_env NATIVEPHP_APP_VERSION_CODE "\"$APP_VERSION_CODE\""
set_env NATIVEPHP_DEEPLINK_SCHEME reelflux
set_env NATIVEPHP_APPEARANCE dark
set_env REELFLUX_WEB_URL https://reelflux.nanika.moe
set_env REELFLUX_API_URL https://mobile-api.nanika.moe
set_env REELFLUX_DISCORD_URL https://discord.gg/R5xtRUZyK7
set_env NATIVEPHP_OTA_ENDPOINT "$OTA_ENDPOINT"
set_env NATIVEPHP_OTA_PROJECT reelflux-mobile
set_env NATIVEPHP_OTA_ARC production
set_env NATIVEPHP_OTA_MODE manual
set_env NATIVEPHP_OTA_SHELL_BUILT_AT "$SHELL_BUILT_AT"
set_env NATIVEPHP_OTA_SHELL_COMMIT "$SHELL_COMMIT"
set_env NATIVEPHP_ANDROID_SDK_LOCATION "$ANDROID_HOME"

composer install --no-dev --no-interaction --prefer-dist
php artisan key:generate --force --no-interaction
php artisan config:clear --no-interaction

php artisan native:install android --no-interaction
php scripts/prepare-native.php --platform=android

OTA_KT="nativephp/android/app/src/nativephp/kotlin/com/nativephp/plugins/mobile_ota/OtaFunctions.kt"
if [ ! -f "$OTA_KT" ] || ! grep -Eq 'COMPILED_SHELL_FINGERPRINT = "[a-f0-9]{64}"' "$OTA_KT"; then
  echo "ERROR: COMPILED_SHELL_FINGERPRINT was not stamped into $OTA_KT" >&2
  exit 1
fi

printf 'sdk.dir=%s\n' "$ANDROID_HOME" > nativephp/android/local.properties

cd nativephp/android
chmod +x ./gradlew
./gradlew :app:assembleRelease --no-daemon --console=plain

APK_DIR="app/build/outputs/apk/release"
RAW_APK=""
for candidate in "$APK_DIR/app-release-unsigned.apk" "$APK_DIR/app-release.apk"; do
  if [ -f "$candidate" ]; then
    RAW_APK="$candidate"
    break
  fi
done
if [ -z "$RAW_APK" ]; then
  RAW_APK="$(find "$APK_DIR" -maxdepth 2 -type f -name '*.apk' | head -n 1 || true)"
fi
if [ -z "$RAW_APK" ] || [ ! -f "$RAW_APK" ]; then
  echo "ERROR: No release APK found under $APK_DIR" >&2
  ls -la "$APK_DIR" || true
  exit 1
fi

ZIPALIGN="$(ls -d "$ANDROID_HOME"/build-tools/*/zipalign | sort -V | tail -n 1)"
APKSIGNER="$(ls -d "$ANDROID_HOME"/build-tools/*/apksigner | sort -V | tail -n 1)"

if "$ZIPALIGN" -c 4 "$RAW_APK" >/dev/null 2>&1; then
  SIGN_INPUT="$RAW_APK"
else
  "$ZIPALIGN" -p -f 4 "$RAW_APK" /tmp/reelflux-aligned.apk
  SIGN_INPUT="/tmp/reelflux-aligned.apk"
fi

"$APKSIGNER" sign \
  --v4-signing-enabled false \
  --ks /tmp/reelflux-release.jks \
  --ks-key-alias "$ANDROID_KEY_ALIAS" \
  --ks-pass file:/tmp/reelflux-keystore.pass \
  --out /tmp/Reelflux.apk \
  "$SIGN_INPUT"

"$APKSIGNER" verify --print-certs /tmp/Reelflux.apk | tee /tmp/reelflux-certs.txt
grep -q 'CN=Reelflux' /tmp/reelflux-certs.txt
ls -lh /tmp/Reelflux.apk
REMOTE_EOF

echo "Downloading signed APK to $APK_PATH..."
mkdir -p "$ROOT_DIR/dist"
rm -f "$APK_PATH"
run_instabox ssh "$BOX" -- -T 'cat /tmp/Reelflux.apk' > "$APK_PATH"

if [ ! -s "$APK_PATH" ]; then
  echo "ERROR: Downloaded APK is empty at $APK_PATH" >&2
  exit 1
fi

unzip -tq "$APK_PATH" >/dev/null
ls -lh "$APK_PATH"
