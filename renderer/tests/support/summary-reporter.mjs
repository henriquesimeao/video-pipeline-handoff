/**
 * Compact `node --test` reporter: prints every diagnostic (`t.diagnostic()` lines of the integration tests and the
 * run totals: tests, pass, fail, duration…) and each failing test with its error, nothing else.
 *
 *   docker compose run --rm --no-deps renderer node --test --test-reporter=./tests/support/summary-reporter.mjs
 */
export default async function* summaryReporter(source) {
  for await (const event of source) {
    if (event.type === 'test:diagnostic') {
      yield `${'  '.repeat(event.data.nesting)}ℹ ${event.data.message}\n`;
    } else if (event.type === 'test:fail' && event.data.details?.type !== 'suite') {
      const error = event.data.details?.error;
      const cause = error?.cause ?? error;
      yield `✖ ${event.data.file ? `${event.data.file.split('/').pop()}: ` : ''}${event.data.name}\n    ${String(cause?.message ?? cause).split('\n').slice(0, 6).join('\n    ')}\n`;
    }
  }
}
