#!/usr/bin/env bash
# Builds dist/Reelflux-unsigned.ipa for a GitHub release. The ipa.kapadiya.net signer signs it.
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
BUILD_DIR="$(mktemp -d)"
IPA_PATH="$ROOT_DIR/dist/Reelflux-unsigned.ipa"
DERIVED_DATA="${DERIVED_DATA:-$BUILD_DIR/DerivedData}"

APP_VERSION="${NATIVEPHP_APP_VERSION:-1.0.0}"
APP_VERSION_CODE="${NATIVEPHP_APP_VERSION_CODE:-1}"
OTA_ENDPOINT="${NATIVEPHP_OTA_ENDPOINT:-https://ota.nanika.moe/reelflux-ota}"
SHELL_BUILT_AT="${NATIVEPHP_OTA_SHELL_BUILT_AT:-$(date -u +%Y-%m-%dT%H:%M:%SZ)}"
SHELL_COMMIT="${NATIVEPHP_OTA_SHELL_COMMIT:-$(git -C "$ROOT_DIR" rev-parse HEAD 2>/dev/null || true)}"

HAD_ENV=0
if [ -f "$ROOT_DIR/.env" ]; then
  HAD_ENV=1
  cp "$ROOT_DIR/.env" "$BUILD_DIR/.env.orig"
fi

cleanup() {
  if [ "$HAD_ENV" -eq 1 ] && [ -f "$BUILD_DIR/.env.orig" ]; then
    mv "$BUILD_DIR/.env.orig" "$ROOT_DIR/.env"
  elif [ "$HAD_ENV" -eq 0 ]; then
    rm -f "$ROOT_DIR/.env"
  fi
  rm -rf "$BUILD_DIR"
}
trap cleanup EXIT

cd "$ROOT_DIR"

EXISTING_APP_KEY=""
if [ -f "$BUILD_DIR/.env.orig" ]; then
  EXISTING_APP_KEY="$(grep -E '^APP_KEY=' "$BUILD_DIR/.env.orig" | head -n 1 | cut -d= -f2- || true)"
fi

cp "$ROOT_DIR/.env.example" "$ROOT_DIR/.env"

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
  ' "$ROOT_DIR/.env" "$key" "$value"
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

if [ -n "$EXISTING_APP_KEY" ]; then
  set_env APP_KEY "$EXISTING_APP_KEY"
else
  php artisan key:generate --force --no-interaction
fi

export APP_NAME="Reelflux"
export APP_ENV="production"
export APP_DEBUG="false"
export NATIVEPHP_APP_ID="moe.nanika.reelflux"
export NATIVEPHP_APP_VERSION="$APP_VERSION"
export NATIVEPHP_APP_VERSION_CODE="$APP_VERSION_CODE"
export NATIVEPHP_DEEPLINK_SCHEME="reelflux"
export NATIVEPHP_APPEARANCE="dark"
export NATIVEPHP_OTA_ENDPOINT="$OTA_ENDPOINT"
export NATIVEPHP_OTA_PROJECT="reelflux-mobile"
export NATIVEPHP_OTA_ARC="production"
export NATIVEPHP_OTA_MODE="manual"
export NATIVEPHP_OTA_SHELL_BUILT_AT="$SHELL_BUILT_AT"
export NATIVEPHP_OTA_SHELL_COMMIT="$SHELL_COMMIT"

php artisan config:clear --no-interaction

if [ "${FORCE_NATIVE_INSTALL:-0}" = "1" ] || [ ! -d "$ROOT_DIR/nativephp/ios/NativePHP.xcodeproj" ]; then
  php artisan native:install ios --no-interaction
fi

php "$ROOT_DIR/scripts/prepare-native.php" --platform=ios

OTA_SWIFT="$ROOT_DIR/nativephp/ios/NativePHP/Bridge/Plugins/Ota/OtaFunctions.swift"
if [ ! -f "$OTA_SWIFT" ] || ! grep -Eq 'compiledShellFingerprint = "[a-f0-9]{64}"' "$OTA_SWIFT"; then
  echo "ERROR: compiledShellFingerprint was not stamped into $OTA_SWIFT" >&2
  exit 1
fi

if [ -d "$ROOT_DIR/nativephp/ios/NativePHP.xcworkspace" ]; then
  XCODE_ARGS=(-workspace "$ROOT_DIR/nativephp/ios/NativePHP.xcworkspace")
else
  XCODE_ARGS=(-project "$ROOT_DIR/nativephp/ios/NativePHP.xcodeproj")
fi

xcodebuild \
  "${XCODE_ARGS[@]}" \
  -scheme NativePHP \
  -sdk iphoneos \
  -configuration Release \
  -destination 'generic/platform=iOS' \
  -derivedDataPath "$DERIVED_DATA" \
  -skipPackagePluginValidation \
  -quiet \
  CODE_SIGNING_ALLOWED=NO \
  CODE_SIGNING_REQUIRED=NO \
  CODE_SIGN_IDENTITY="" \
  build

APP_BUNDLE="$(find "$DERIVED_DATA/Build/Products/Release-iphoneos" -maxdepth 1 -type d -name '*.app' | head -n 1)"
if [ -z "$APP_BUNDLE" ] || [ ! -d "$APP_BUNDLE" ]; then
  echo "ERROR: No .app bundle produced under $DERIVED_DATA/Build/Products/Release-iphoneos" >&2
  exit 1
fi

mkdir -p "$BUILD_DIR/Payload" "$ROOT_DIR/dist"
TARGET_APP="$BUILD_DIR/Payload/$(basename "$APP_BUNDLE")"
ditto "$APP_BUNDLE" "$TARGET_APP"

if [ -f "$TARGET_APP/Info.plist" ]; then
  /usr/libexec/PlistBuddy -c "Set :CFBundleName Reelflux" "$TARGET_APP/Info.plist" \
    || /usr/libexec/PlistBuddy -c "Add :CFBundleName string Reelflux" "$TARGET_APP/Info.plist"
  /usr/libexec/PlistBuddy -c "Set :ITSAppUsesNonExemptEncryption false" "$TARGET_APP/Info.plist" \
    || /usr/libexec/PlistBuddy -c "Add :ITSAppUsesNonExemptEncryption bool false" "$TARGET_APP/Info.plist"
fi

rm -f "$IPA_PATH"
(cd "$BUILD_DIR" && zip -qry "$IPA_PATH" Payload)
ls -lh "$IPA_PATH"
