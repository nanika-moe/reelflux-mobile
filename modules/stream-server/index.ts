import { requireNativeModule } from "expo";

export type StreamOptions = {
  /** An http(s) HLS playlist (master or media), or the MP4 file for "dramabox". */
  url: string;
  /** "shortmax" also decrypts ShortMax segments; "dramabox" decrypts an `*.encrypt.mp4` file. */
  mode: "hls" | "shortmax" | "dramabox";
  /** Sent with every upstream request. */
  headers?: Record<string, string>;
  /** The 16-byte AES-128 key, for playlists that name GoodShort's `local://offline-key`. */
  hlsKeyBase64?: string;
  /** Force full-segment AES-CBC decryption for ShortMax streams when the URL is sealed. */
  fullSegment?: boolean;
  /** Required for "dramabox": the 16-character key that opens the file's wrapped sample key. */
  dramaboxMasterKey?: string;
};

type StreamServerModule = {
  prepareStream(options: StreamOptions): Promise<string>;
  clearStreams(): Promise<void>;
};

const native = requireNativeModule<StreamServerModule>("ReelfluxStreamServer");

/** Registers a stream on the 127.0.0.1 server of the app and returns the URL that the player loads. */
export function prepareStream(options: StreamOptions): Promise<string> {
  return native.prepareStream(options);
}

export function clearStreams(): Promise<void> {
  return native.clearStreams();
}
