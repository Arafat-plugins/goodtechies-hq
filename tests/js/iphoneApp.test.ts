import assert from 'node:assert/strict';
import { test } from 'node:test';
import { inIphoneApp } from '../../resources/js/lib/push.ts';

const ua = (tail: string) => `Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 ${tail}`;

test('the iPhone app shows its own notifications from 1.1.0 on', () => {
    assert.equal(inIphoneApp(ua('goodERP-iOS/1.1.0')), true);
    assert.equal(inIphoneApp(ua('goodERP-iOS/1.10.2')), true);
    assert.equal(inIphoneApp(ua('goodERP-iOS/2.0.0')), true);
    assert.equal(inIphoneApp(ua('goodERP-iOS/1.0.0')), false);
    assert.equal(inIphoneApp(ua('Safari/604.1')), false);
});
