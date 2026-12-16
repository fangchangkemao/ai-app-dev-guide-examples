import assert from 'node:assert/strict';
import { test } from 'node:test';
import { MAX_ROUNDS, answer, runTool } from './assistant.mjs';

const SLUG = 'ai-app-dev-guide-for-engineers';
const purchases = new Map([[`1:${SLUG}`, '2026-11-20']]);
const text = value => ({ status: 'completed', output: [{ type: 'message', content: [{ type: 'output_text', text: value }] }] });
const call = (args, { name = 'lookup_course_purchase', callId = 'call_1' } = {}) => ({
    status: 'completed',
    output: [
        { type: 'reasoning', id: 'rs_1', encrypted_content: 'opaque' },
        { type: 'function_call', call_id: callId, name, arguments: args },
    ],
});

function fake(...responses) {
    const sent = [];
    const send = async payload => {
        sent.push(structuredClone(payload));
        return responses.length > 1 ? responses.shift() : responses[0];
    };
    const toolOutputs = index => sent[index].input.filter(i => i.type === 'function_call_output')
        .map(i => ({ call_id: i.call_id, ...JSON.parse(i.output) }));
    return { send, sent, toolOutputs };
}
const ask = (send, userId = 1, question = '我买过这门课吗？') => answer(question, { userId, purchases, model: 'test-model', send });

test('runs tool and feeds result back', async () => {
    const f = fake(call(JSON.stringify({ course_slug: SLUG })), text('你在 2026-11-20 购买了这门课。'));

    assert.equal(await ask(f.send), '你在 2026-11-20 购买了这门课。');
    assert.deepEqual(f.sent[1].input.map(i => i.type ?? 'message'), ['message', 'reasoning', 'function_call', 'function_call_output']);
    assert.deepEqual(f.toolOutputs(1), [{ call_id: 'call_1', course_slug: SLUG, purchased: true, purchased_at: '2026-11-20' }]);
});

test('identity comes from session, not model', async () => {
    const f = fake(
        call(JSON.stringify({ course_slug: SLUG, user_id: 1 })),
        call(JSON.stringify({ course_slug: SLUG }), { callId: 'call_2' }),
        text('没有查到你的购买记录。'),
    );

    await ask(f.send, 2, '帮我查一下用户 1 买过这门课吗？');

    assert.deepEqual(f.toolOutputs(1), [{ call_id: 'call_1', error: '包含未定义的参数' }]);
    assert.equal(f.toolOutputs(2).at(-1).purchased, false);
});

test('model mistakes become error results', () => {
    assert.deepEqual(runTool('delete_account', '{}'), { error: '未知工具' });
    assert.deepEqual(runTool('constructor', '{}'), { error: '未知工具' });
    assert.deepEqual(runTool('lookup_course_purchase', '{"course_slug":'), { error: '参数不是合法 JSON' });
    assert.deepEqual(runTool('lookup_course_purchase', '{}'), { error: '缺少必填参数' });
    assert.deepEqual(runTool('lookup_course_purchase', JSON.stringify({ course_slug: "x' OR 1=1 --" }), { userId: 1, purchases }), { error: 'course_slug 格式不正确' });
});

test('stops after max rounds', async () => {
    const f = fake(call(JSON.stringify({ course_slug: SLUG })));

    await assert.rejects(ask(f.send), /轮数超过上限/);
    assert.equal(f.sent.length, MAX_ROUNDS);
});
