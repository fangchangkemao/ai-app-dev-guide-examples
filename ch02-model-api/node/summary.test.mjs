// 不发真实请求：替换 globalThis.fetch 后原样执行文章里的 summary.mjs。
import assert from 'node:assert/strict';
import { test } from 'node:test';

process.env.OPENAI_API_KEY = 'test-key';
process.env.OPENAI_MODEL = 'test-model';

let run = 0;
async function runWith(data, status = 200) {
    const sent = {};
    const printed = [];
    const realFetch = globalThis.fetch;
    const realLog = console.log;
    globalThis.fetch = async (url, init) => {
        Object.assign(sent, { url, headers: init.headers, body: JSON.parse(init.body) });
        return new Response(JSON.stringify(data), { status });
    };
    console.log = (...args) => printed.push(args.join(' '));
    try {
        await import(`./summary.mjs?run=${++run}`); // 查询串让每次都重新执行脚本
    } finally {
        globalThis.fetch = realFetch;
        console.log = realLog;
    }
    return { sent, printed };
}

const message = (...parts) => ({ status: 'completed', output: [{ type: 'reasoning' }, { type: 'message', content: parts }] });

test('prints joined text and sends expected request', async () => {
    const { sent, printed } = await runWith(message({ type: 'output_text', text: '要点一。' }, { type: 'output_text', text: '要点二。' }));

    assert.deepEqual(printed, ['要点一。要点二。']);
    assert.equal(sent.url, 'https://api.openai.com/v1/responses');
    assert.equal(sent.headers.Authorization, 'Bearer test-key');
    assert.equal(sent.body.model, 'test-model');
    assert.equal(sent.body.store, false);
});

test('upstream error, incomplete, refusal and empty text all throw', async () => {
    await assert.rejects(runWith({}, 500), /上游 HTTP 500/);
    await assert.rejects(runWith({ status: 'incomplete', output: [] }), /响应未完成/);
    await assert.rejects(runWith(message({ type: 'refusal', refusal: '无法协助' })), /模型拒绝了本次请求/);
    await assert.rejects(runWith(message({ type: 'output_text', text: ' \n' })), /没有可展示文本/);
});
