const { withMainActivity } = require('expo/config-plugins');

/**
 * Every screen of this app is privileged (figures, customer accounts, the password prompts), so the whole window is
 * marked FLAG_SECURE: Android blocks screenshots and screen recording and shows a blank card in the recent-apps list.
 */
const FLAG = 'window.setFlags(android.view.WindowManager.LayoutParams.FLAG_SECURE, android.view.WindowManager.LayoutParams.FLAG_SECURE)';

function addSecureFlag(source) {
  if (source.includes('FLAG_SECURE')) return source;
  const next = source.replace(/^(\s*)super\.onCreate\([^)]*\);?[ \t]*$/m, (line, indent) => `${line}\n${indent}${FLAG}`);
  // Failing the build is better than shipping an app whose screens can be captured.
  if (next === source) throw new Error('withSecureScreen: super.onCreate not found in MainActivity');
  return next;
}

module.exports = function withSecureScreen(config) {
  return withMainActivity(config, (mod) => {
    mod.modResults.contents = addSecureFlag(mod.modResults.contents);
    return mod;
  });
};
module.exports.addSecureFlag = addSecureFlag;
