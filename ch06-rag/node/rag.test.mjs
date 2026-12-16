import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import { test } from 'node:test';
import { ANSWER_SCHEMA, NO_MATERIAL, answer, buildContext, cosine, indexDocument, parseDocument, retrieve, splitMarkdown } from './rag.mjs';

const read = path => readFileSync(new URL(`../${path}`, import.meta.url), 'utf8');
// 固定向量：三个维度分别代表「退款」「安装」「版主事务」
const VECTORS = { 退款审核: [0.9, 0, 0.4], 退款: [1, 0, 0], 环境要求: [0, 1, 0], 违规帖处理: [0, 0.1, 1] };
// 假的 Embeddings：按文本里出现的小节名返回固定向量
const embed = async texts => texts.map(text => Object.entries(VECTORS).find(([key]) => text.includes(key))?.[1] ?? [0, 0, 0]);
const knowledgeBase = async () => (await Promise.all(
    readdirSync(new URL('../docs/', import.meta.url)).sort().map(name => indexDocument(name, read(`docs/${name}`), { embed })),
)).flat();
const modelSays = (value, sent = []) => async payload => {
    sent.push(payload);
    const text = typeof value === 'string' ? value : JSON.stringify(value);
    return { status: 'completed', output: [{ type: 'message', content: [{ type: 'output_text', text }] }] };
};

test('chunker matches the fixture shared with PHP and Python', () => {
    const expected = JSON.parse(read('chunks.expected.json'));

    assert.deepEqual(splitMarkdown(parseDocument(read(expected.document)).body, expected.max_chars), expected.chunks);
});

test('overlong paragraph is split by lines', () => {
    const chunks = splitMarkdown('第一行\n第二行\n这一行本身就超过了上限\n第四行', 7);

    assert.deepEqual(chunks.map(c => c.text), ['第一行\n第二行', '这一行本身就超过了上限', '第四行']);
    assert.deepEqual(chunks.map(c => c.start_line), [1, 3, 4]);
});

test('cosine', () => {
    assert.ok(Math.abs(cosine([1, 2, 3], [2, 4, 6]) - 1) < 1e-9);
    assert.equal(cosine([1, 0], [0, 1]), 0);
    assert.throws(() => cosine([1, 2, 3], [1, 2]), RangeError);
});

test('chunks the asker may not see never enter the ranking', async () => {
    const chunks = await knowledgeBase();

    const member = retrieve(chunks, [0, 0, 1], ['public'], { topK: 50 });
    const moderator = retrieve(chunks, [0, 0, 1], ['public', 'moderators'], { topK: 50 });

    assert.ok(member.every(r => r.chunk.audience === 'public'));
    assert.equal(moderator[0].chunk.heading, '版主手册 > 违规帖处理');
});

test('answers with citations that point back to the source', async () => {
    const sent = [];
    const send = modelSays({ answerable: true, answer: '购买后 7 天内可以申请退款 [1]。', citations: [1] }, sent);

    const result = await answer('购买后多少天内可以申请退款', { chunks: await knowledgeBase(), audiences: ['public'], model: 'test-model', embed, send });

    assert.deepEqual(result.citations, [{ number: 1, document: 'course-faq.md', heading: '课程常见问题 > 退款', start_line: 10, end_line: 12 }]);
    assert.ok(sent[0].input.startsWith('资料：\n[1] 课程常见问题 > 退款\n购买后 7 天内可以申请退款'));
    assert.ok(!sent[0].input.includes('审核备注')); // 版主手册里的「退款审核」没有进入普通用户的上下文
    assert.deepEqual(sent[0].text.format.schema, ANSWER_SCHEMA);
});

test('untraceable citations are rejected', async () => {
    const chunks = await knowledgeBase();
    for (const bad of [
        { answerable: true, answer: '30 天内都可以退 [7]。', citations: [7] },
        { answerable: true, answer: '30 天内都可以退。', citations: [] },
        { answerable: true, answer: '可以 [1]，另见 [2]。', citations: [1] },
        '购买后 7 天内可以申请退款。',
    ]) {
        await assert.rejects(answer('退款', { chunks, audiences: ['public'], model: 'm', embed, send: modelSays(bad), topK: 1 }), /引用检查/);
    }
});

test('model is not called when nothing was retrieved', async () => {
    const sent = [];

    const result = await answer('今天天气怎么样', { chunks: await knowledgeBase(), audiences: ['public'], model: 'm', embed, send: modelSays({}, sent) });

    assert.deepEqual(result, { answerable: false, text: NO_MATERIAL, citations: [] });
    assert.equal(sent.length, 0);
});

test('material is trimmed to the budget', async () => {
    const results = retrieve(await knowledgeBase(), [1, 0, 0], ['public'], { topK: 50 });
    const first = `[1] ${results[0].chunk.heading}\n${results[0].chunk.text}`;

    assert.equal(buildContext(results, { budget: Buffer.byteLength(first + '\n\n') }).text, first);
});
