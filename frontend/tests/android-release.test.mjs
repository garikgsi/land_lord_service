import assert from 'node:assert/strict';
import test from 'node:test';
import { fetchAndroidRelease } from '../src/use/androidRelease.ts';

const release = {
  versionCode: 2,
  versionName: '1.0.1',
  apkUrl: 'https://downloads.example.test/releases/v1.0.1/land-lord-service.apk',
  sha256: 'a'.repeat(64),
  sizeBytes: 1024,
  releaseNotes: 'Обновление Android.',
};

test('the public Android manifest gives the footer the APK of the current release', async (t) => {
  const request = t.mock.method(globalThis, 'fetch', async () => Response.json(release));

  assert.deepEqual(await fetchAndroidRelease(), release);
  const [url, options] = request.mock.calls[0].arguments;

  assert.equal(url, '/android/latest.json');
  assert.equal(options.credentials, 'omit');
  assert.equal(options.cache, 'no-store');
});

test('the footer has no Android download when there is no usable release', async (t) => {
  const request = t.mock.method(globalThis, 'fetch');
  const responses = [
    new Response(null, { status: 404 }),
    new Response('<html>Not a manifest</html>'),
    Response.json({ ...release, versionCode: 0 }),
    Response.json({ ...release, apkUrl: 'http://downloads.example.test/app.apk' }),
    Response.json({ ...release, apkUrl: 'https://downloads.example.test/' }),
  ];

  for (const response of responses) {
    request.mock.mockImplementation(async () => response);
    assert.equal(await fetchAndroidRelease(), null);
  }

  request.mock.mockImplementation(async () => {
    throw new TypeError('Network unavailable');
  });
  assert.equal(await fetchAndroidRelease(), null);
});
