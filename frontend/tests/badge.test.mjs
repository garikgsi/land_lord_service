import test from 'node:test';
import assert from 'node:assert/strict';
import { createServer } from 'vite';
import { createSSRApp, h } from 'vue';
import { renderToString } from 'vue/server-renderer';
import { createRouter, createMemoryHistory } from 'vue-router';
import useBadge from '../src/use/badge.ts';

test('badge colours use one base hue for both themes', () => {
  const { baseColor } = useBadge();

  assert.deepEqual(
    [undefined, null, 'invalid', '#fff;', 'red', 'green', '#bce2fa'].map(baseColor),
    ['var(--tblr-azure)', 'var(--tblr-azure)', 'var(--tblr-azure)', 'var(--tblr-azure)', 'var(--tblr-red)', 'var(--tblr-green)', '#bce2fa'],
  );
});

test('the Basic badge supports links and buttons with the same shared shell', async () => {
  const server = await createServer({ server: { middlewareMode: true }, logLevel: 'error' });

  try {
    const { default: Badge } = await server.ssrLoadModule('/src/components/ui/Badge.vue');
    const app = createSSRApp({
      render: () =>
        h('div', [
          h(Badge, {}, () => 'Info'),
          h(Badge, { to: '/objects/1', entityColor: '#c6cdf6', wrap: true }, () => 'Object'),
          h(Badge, { action: true, color: 'green' }, () => 'Meter'),
        ]),
    });

    app.use(createRouter({ history: createMemoryHistory(), routes: [] }));
    const html = await renderToString(app);

    assert.match(html, /<a [^>]*class="[^"]*project-badge--entity/);
    assert.doesNotMatch(html, /<(?:span|button) [^>]*class="[^"]*project-badge--entity/);

    assert.deepEqual(
      [
        '--project-badge-base:var(--tblr-azure)',
        'project-badge',
        'href="/objects/1"',
        '--project-badge-base:#c6cdf6',
        'project-badge--wrap',
        '<button',
        'type="button"',
      ].map((text) => html.includes(text)),
      [true, true, true, true, true, true, true],
    );
  } finally {
    await server.close();
  }
});
