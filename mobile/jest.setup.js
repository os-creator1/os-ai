// NetInfo is a native module; its own mock reports "connected".
jest.mock('@react-native-community/netinfo', () => require('@react-native-community/netinfo/jest/netinfo-mock.js'));
// Native call modules are not linked under Jest: inert stand-ins keep every suite independent of them.
jest.mock('react-native-callkeep', () => ({ __esModule: true, default: { setup: async () => true, addEventListener: () => ({ remove() {} }), displayIncomingCall() {}, updateDisplay() {}, endCall() {}, reportEndCallWithUUID() {}, setCurrentCallActive() {} } }));
jest.mock('react-native-voip-push-notification', () => ({ __esModule: true, default: { addEventListener() {}, registerVoipToken() {}, onVoipNotificationCompleted() {} } }));
