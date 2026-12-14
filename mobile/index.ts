import { registerRootComponent } from 'expo';

import App from './App';
import { installNativeCalls } from './src/calling/native/bootstrap';

// Native incoming calls: handlers must exist before React starts (a call wake-up can launch the app with no screen).
installNativeCalls();

// registerRootComponent calls AppRegistry.registerComponent('main', () => App);
// It also ensures that whether you load the app in Expo Go or in a native build,
// the environment is set up appropriately
registerRootComponent(App);
