Pod::Spec.new do |s|
  s.name             = 'darmaltoon_device_key'
  s.version          = '0.1.0'
  s.summary          = 'Device-bound licensing proofs.'
  s.description      = 'Registers device proof keys for foreground and headless engines.'
  s.homepage         = 'https://darmaltoon.com'
  s.license          = { :type => 'MIT' }
  s.author           = { 'Darmaltoon' => 'support@darmaltoon.com' }
  s.source           = { :path => '.' }
  s.source_files     = 'Classes/**/*'
  s.dependency 'Flutter'
  s.platform         = :ios, '13.0'
  s.swift_version    = '5.0'
end
