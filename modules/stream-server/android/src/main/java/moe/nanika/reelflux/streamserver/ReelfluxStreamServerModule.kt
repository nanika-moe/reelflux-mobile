package moe.nanika.reelflux.streamserver

import expo.modules.kotlin.exception.CodedException
import expo.modules.kotlin.modules.Module
import expo.modules.kotlin.modules.ModuleDefinition
import expo.modules.kotlin.records.Field
import expo.modules.kotlin.records.Record
import expo.modules.kotlin.types.OptimizedRecord

@OptimizedRecord
class PrepareStreamOptions(
  @Field var url: String = "",
  @Field var mode: String = "",
  @Field var headers: Map<String, String>? = null,
  @Field var hlsKeyBase64: String? = null,
  @Field var fullSegment: Boolean? = null,
  @Field var dramaboxMasterKey: String? = null,
) : Record

internal class StreamServerException(
  message: String,
  cause: Throwable? = null,
) : CodedException(message = message, cause = cause)

class ReelfluxStreamServerModule : Module() {
  override fun definition() = ModuleDefinition {
    Name("ReelfluxStreamServer")

    AsyncFunction("prepareStream") { options: PrepareStreamOptions ->
      try {
        ReelfluxLocalStreamServer.register(
          urlString = options.url,
          modeString = options.mode,
          headers = options.headers,
          hlsKeyBase64 = options.hlsKeyBase64,
          fullSegment = options.fullSegment ?: false,
          dramaboxMasterKey = options.dramaboxMasterKey,
        )
      } catch (e: ReelfluxLocalStreamServer.ServerException) {
        throw StreamServerException(e.message ?: "Invalid stream options", e)
      }
    }

    AsyncFunction("clearStreams") {
      ReelfluxLocalStreamServer.clearSessions()
    }
  }
}
