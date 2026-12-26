const { addSecureFlag } = require('../plugins/withSecureScreen');

const activity = `class MainActivity : ReactActivity() {
  override fun onCreate(savedInstanceState: Bundle?) {
    super.onCreate(null)
  }
}`;

test('marks the window secure right after onCreate, once', () => {
  const out = addSecureFlag(activity);
  expect(out).toMatch(/super\.onCreate\(null\)\n {4}window\.setFlags\([^\n]*FLAG_SECURE/);
  expect(addSecureFlag(out)).toBe(out);
});

test('fails the build rather than shipping without it', () => {
  expect(() => addSecureFlag('class MainActivity')).toThrow(/super\.onCreate/);
});
