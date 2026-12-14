/**
 * Native incoming calls, iOS half: the PushKit (VoIP push) delegate on the app delegate, so a call push can start the app from NOTHING and
 * report to CallKit immediately (iOS terminates an app that takes a VoIP push and does not). JS cannot do this: it may not be running yet.
 *
 * Text edits to the generated AppDelegate.swift and bridging header. If Expo changes the template so an anchor is not found, this THROWS,
 * so a build never silently ships without closed-app ringing. Android needs no code here: react-native-callkeep's plugin registers the
 * ConnectionService, and the push arrives through expo-notifications' background task.
 */
const fs = require('fs');
const path = require('path');
const { withDangerousMod, withPlugins, withAndroidManifest, AndroidConfig } = require('expo/config-plugins');

const BRIDGE_MARK = '// MotionGrove native calls';
const BRIDGE = `
${BRIDGE_MARK}
#import <PushKit/PushKit.h>
#if __has_include(<RNVoipPushNotification/RNVoipPushNotificationManager.h>)
#import <RNVoipPushNotification/RNVoipPushNotificationManager.h>
#else
#import "RNVoipPushNotificationManager.h"
#endif
#if __has_include(<RNCallKeep/RNCallKeep.h>)
#import <RNCallKeep/RNCallKeep.h>
#else
#import "RNCallKeep.h"
#endif
`;

const SWIFT_MARK = '// MotionGrove native calls (PushKit)';
const SWIFT_EXTENSION = `
${SWIFT_MARK}
extension AppDelegate: PKPushRegistryDelegate {
  func pushRegistry(_ registry: PKPushRegistry, didUpdate pushCredentials: PKPushCredentials, for type: PKPushType) {
    RNVoipPushNotificationManager.didUpdatePushCredentials(pushCredentials, forType: type.rawValue)
  }

  func pushRegistry(_ registry: PKPushRegistry, didInvalidatePushTokenFor type: PKPushType) {
    RNVoipPushNotificationManager.didInvalidatePushToken(forType: type.rawValue)
  }

  func pushRegistry(
    _ registry: PKPushRegistry,
    didReceiveIncomingPushWith payload: PKPushPayload,
    for type: PKPushType,
    completion: @escaping () -> Void
  ) {
    // iOS requires CallKit to be told about the call BEFORE this returns, or it stops delivering VoIP pushes to the app.
    let dict = payload.dictionaryPayload
    var meta = dict["metadata"] as? [String: Any]
    if meta == nil, let text = dict["metadata"] as? String, let data = text.data(using: .utf8) {
      meta = (try? JSONSerialization.jsonObject(with: data)) as? [String: Any]
    }
    let uuid = ((meta?["call_id"] as? String).flatMap { UUID(uuidString: $0) } ?? UUID()).uuidString.lowercased()
    let number = (meta?["caller_number"] as? String) ?? "Unknown caller"
    let name = ((meta?["caller_name"] as? String).flatMap { $0.isEmpty ? nil : $0 }) ?? number

    RNVoipPushNotificationManager.didReceiveIncomingPush(with: payload, forType: type.rawValue)
    RNCallKeep.reportNewIncomingCall(
      uuid, handle: number, handleType: "number", hasVideo: false, localizedCallerName: name,
      supportsHolding: false, supportsDTMF: false, supportsGrouping: false, supportsUngrouping: false,
      fromPushKit: true, payload: nil, withCompletionHandler: nil
    )
    completion()
  }
}
`;

function must(source, anchor, what) {
  if (!source.includes(anchor)) throw new Error(`withNativeCalls: cannot find ${what} in the generated iOS project. The Expo template changed; update plugins/withNativeCalls.js.`);
}

const withIosPushKit = (config) =>
  withDangerousMod(config, ['ios', (cfg) => {
    const dir = path.join(cfg.modRequest.platformProjectRoot, cfg.modRequest.projectName);

    const bridgePath = path.join(dir, `${cfg.modRequest.projectName}-Bridging-Header.h`);
    let bridge = fs.readFileSync(bridgePath, 'utf8');
    if (!bridge.includes(BRIDGE_MARK)) fs.writeFileSync(bridgePath, bridge.trimEnd() + '\n' + BRIDGE);

    const delegatePath = path.join(dir, 'AppDelegate.swift');
    let src = fs.readFileSync(delegatePath, 'utf8');
    if (!src.includes(SWIFT_MARK)) {
      const anchor = 'return super.application(application, didFinishLaunchingWithOptions: launchOptions)';
      must(src, anchor, 'the didFinishLaunching return in AppDelegate.swift');
      must(src, 'import ReactAppDependencyProvider', 'the imports in AppDelegate.swift');
      src = src.replace('import ReactAppDependencyProvider', 'import ReactAppDependencyProvider\nimport PushKit');
      // Register for VoIP pushes as early as possible (before JS), so a push can launch the app.
      src = src.replace(anchor, `RNVoipPushNotificationManager.voipRegistration()\n    ${anchor}`);
      src = src.trimEnd() + '\n' + SWIFT_EXTENSION;
      fs.writeFileSync(delegatePath, src);
    }
    return cfg;
  }]);

/** Telecom / ConnectionService permissions beyond what react-native-callkeep's plugin adds. */
const withAndroidCallPermissions = (config) =>
  AndroidConfig.Permissions.withPermissions(config, [
    'android.permission.FOREGROUND_SERVICE_PHONE_CALL',
    'android.permission.MANAGE_OWN_CALLS',
    'android.permission.READ_PHONE_STATE',
    'android.permission.READ_PHONE_NUMBERS',
    'android.permission.CALL_PHONE',
  ]);

/** The calling account the person sees in Android settings is ours, not the library's default label. */
const withAndroidAccountLabel = (config) =>
  withAndroidManifest(config, (cfg) => {
    const app = AndroidConfig.Manifest.getMainApplicationOrThrow(cfg.modResults);
    const svc = (app.service || []).find((s) => s.$['android:name'] === 'io.wazo.callkeep.VoiceConnectionService');
    if (svc) svc.$['android:label'] = 'MotionGrove';
    return cfg;
  });

module.exports = (config) => withPlugins(config, [withIosPushKit, withAndroidCallPermissions, withAndroidAccountLabel]);
module.exports.SWIFT_EXTENSION = SWIFT_EXTENSION;
