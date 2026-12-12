// node --test packages/editor/recovery-core.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { askBeforeLeaving } from './recovery-core.mjs';

test('leaving the page with the backup codes shown and not kept asks first (standalone.md §10.4, #230 low-1)', () => {
  // Shown, nothing done with them yet: asked.
  assert.equal(askBeforeLeaving({ shown: 10, kept: false }), true);
  // Copied, saved as a file, printed or ticked as kept: not asked.
  assert.equal(askBeforeLeaving({ shown: 10, kept: true }), false);
  // None shown (closed, never issued): not asked.
  assert.equal(askBeforeLeaving({ shown: 0, kept: false }), false);
  assert.equal(askBeforeLeaving({ shown: 0, kept: true }), false);
  assert.equal(askBeforeLeaving({}), false);
});
