Pod::Spec.new do |s|
  s.name           = 'ReelfluxStreamServer'
  s.version        = '1.0.0'
  s.summary        = 'Local 127.0.0.1 HLS stream proxy and ShortMax decryptor for Reelflux.'
  s.description    = 'Local 127.0.0.1 HTTP loopback server that rewrites HLS playlists, serves offline AES-128 keys, and decrypts ShortMax segments.'
  s.license        = 'MIT'
  s.author         = 'Reelflux'
  s.homepage       = 'https://reelflux.nanika.moe'
  s.platforms      = { :ios => '16.4' }
  s.swift_version  = '5.9'
  s.source         = { :git => '' }
  s.static_framework = true

  s.dependency 'ExpoModulesCore'

  s.source_files = "**/*.{h,m,swift}"
  s.pod_target_xcconfig = {
    'DEFINES_MODULE' => 'YES',
    'SWIFT_COMPILATION_MODE' => 'wholemodule'
  }
end
