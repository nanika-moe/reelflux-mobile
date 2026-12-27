import ExpoModulesCore
import Foundation

internal struct PrepareStreamOptions: Record {
  @Field var url: String = ""
  @Field var mode: String = ""
  @Field var headers: [String: String]?
  @Field var hlsKeyBase64: String?
  @Field var fullSegment: Bool?
  @Field var dramaboxMasterKey: String?
}

internal final class StreamServerException: GenericException<String>, @unchecked Sendable {
  override var reason: String { param }
}

public final class ReelfluxStreamServerModule: Module {
  public func definition() -> ModuleDefinition {
    Name("ReelfluxStreamServer")

    AsyncFunction("prepareStream") { (options: PrepareStreamOptions) throws -> String in
      do {
        let localURL = try ReelfluxLocalStreamServer.shared.register(
          urlString: options.url,
          modeString: options.mode,
          headers: options.headers,
          hlsKeyBase64: options.hlsKeyBase64,
          fullSegment: options.fullSegment ?? false,
          dramaboxMasterKey: options.dramaboxMasterKey
        )
        return localURL.absoluteString
      } catch let error as ReelfluxLocalStreamServer.ServerError {
        throw StreamServerException(error.message)
      }
    }

    AsyncFunction("clearStreams") {
      ReelfluxLocalStreamServer.shared.clearSessions()
    }

    OnAppEntersForeground {
      ReelfluxLocalStreamServer.shared.ensureListeningAfterForeground()
    }
  }
}
