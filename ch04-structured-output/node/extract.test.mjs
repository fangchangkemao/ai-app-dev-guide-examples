import assert from 'node:assert/strict';
import { test } from 'node:test';
import { StructuredOutputError, businessErrors, extract } from './extract.mjs';

const POST = '升级到 Laravel 13.2 后，Docker 里执行 php artisan migrate 报 SQLSTATE[HY000] [2002] Connection refused。本机直接跑没问题。';
const VALID = {
    category: 'database',
    framework_version: 'Laravel 13.2',
    environment: 'Docker',
    error_text: 'SQLSTATE[HY000] [2002] Connection refused',
    repro_steps: ['在 Docker 里执行 php artisan migrate'],
    needs_more_info: false,
};
const completed = text => ({ status: 'completed', output: [{ type: 'message', content: [{ type: 'output_text', text }] }] });
const run = text => extract(POST, { model: 'm', send: async () => completed(text) });

test('returns checked object and requests strict schema', async () => {
    const sent = [];
    const issue = await extract(POST, { model: 'test-model', send: async p => (sent.push(p), completed(JSON.stringify(VALID))) });

    assert.deepEqual(issue, VALID);
    const { type, name, strict, schema } = sent[0].text.format;
    assert.deepEqual([type, name, strict, schema.additionalProperties], ['json_schema', 'install_issue', true, false]);
    assert.equal(sent[0].store, false);
});

test('format errors', async () => {
    const { environment, ...dropped } = VALID;
    const cases = {
        '不是合法 JSON': '好的：{"category":"database"}',
        '缺少字段 environment': JSON.stringify(dropped),
        '多余字段 confidence': JSON.stringify({ ...VALID, confidence: 0.9 }),
        'category 不在允许值内': JSON.stringify({ ...VALID, category: 'network' }),
        'needs_more_info 必须是布尔值': JSON.stringify({ ...VALID, needs_more_info: 'false' }),
    };
    for (const [message, text] of Object.entries(cases)) {
        await assert.rejects(run(text), e => e instanceof StructuredOutputError && e.reason === 'format' && e.errors.includes(message), message);
    }
});

test('well-formed but fabricated content is a business error', async () => {
    await assert.rejects(
        run(JSON.stringify({ ...VALID, error_text: 'Access denied for user root' })),
        e => e.reason === 'business' && e.errors[0] === 'error_text 不是原文中的文字',
    );
    assert.deepEqual(businessErrors({ ...VALID, environment: null }, POST), ['关键信息缺失时 needs_more_info 必须为 true']);
    assert.deepEqual(businessErrors({ ...VALID, environment: null, needs_more_info: true }, POST), []);
});

test('empty strings count as missing', () => {
    const empty = { ...VALID, framework_version: '', environment: '  ', error_text: '' };
    assert.deepEqual(businessErrors(empty, POST), ['关键信息缺失时 needs_more_info 必须为 true']);
    assert.deepEqual(businessErrors({ ...empty, needs_more_info: true }, POST), []);
});

test('refusal and truncation are not parsed', async () => {
    const refusal = { status: 'completed', output: [{ type: 'message', content: [{ type: 'refusal', refusal: '无法协助' }] }] };
    await assert.rejects(extract(POST, { model: 'm', send: async () => refusal }), /拒绝/);
    await assert.rejects(extract(POST, { model: 'm', send: async () => ({ status: 'incomplete', output: [] }) }), /未完成/);
});
