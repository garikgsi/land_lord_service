import type { AndroidRelease } from '../types/models/AndroidRelease';

const server = (import.meta.env?.VITE_API_BASE_URL ?? '').replace(/\/$/, '');

export async function fetchAndroidRelease(signal?: AbortSignal): Promise<AndroidRelease | null> {
  try {
    const response = await fetch(`${server}/android/latest.json`, {
      cache: 'no-store',
      credentials: 'omit',
      signal,
    });

    if (!response.ok) return null;

    const release: AndroidRelease | null = await response.json();

    if (
      !release ||
      !Number.isSafeInteger(release.versionCode) ||
      release.versionCode < 1 ||
      typeof release.versionName !== 'string' ||
      !release.versionName.trim() ||
      typeof release.apkUrl !== 'string' ||
      typeof release.sha256 !== 'string' ||
      !/^[a-f0-9]{64}$/i.test(release.sha256) ||
      !Number.isSafeInteger(release.sizeBytes) ||
      release.sizeBytes < 1 ||
      typeof release.releaseNotes !== 'string'
    ) {
      return null;
    }

    const apk = new URL(release.apkUrl);

    if (apk.protocol !== 'https:' || apk.username || apk.password || !apk.pathname.endsWith('.apk')) {
      return null;
    }

    return release;
  } catch {
    return null;
  }
}
