import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import { test } from 'node:test';
import { advance, confirm, newRun, parseCall } from './agent.mjs';

const dir = new URL('../trajectories/', import.meta.url);
const names = readdirSync(dir).filter(name => name.endsWith('.json')).sort();
const load = name => JSON.parse(readFileSync(new URL(name.endsWith('.json') ? name : `${name}.json`, dir), 'utf8'));

// 按顺序放出录好的响应；用完了还来要，说明循环多问了一次模型
function recorded(responses) {
    const queue = [...responses];
    const sent = [];
    const send = async payload => {
        sent.push(structuredClone(payload));
        if (queue.length === 0) throw new Error('响应用完了');
        const item = queue.shift();
        if (item instanceof Error) throw item;
        return item;
    };
    return { send, sent, queue };
}
const envFor = (t, send) => ({ send, model: 'test-model', maxSteps: t.limits.max_steps, maxCostUsd: t.limits.max_cost_usd,
    prices: t.price_per_million, purchases: t.purchases, refunds: [], today: t.today });

test('replays every recorded trajectory', async () => {
    assert.equal(names.length, 6);
    for (const name of names) {
        const t = load(name);
        const r = recorded(t.responses);
        const env = envFor(t, r.send);

        const run = await advance(newRun(t.message, t.user_id), env);
        for (const approved of t.confirmations) {
            assert.equal(run.status, 'waiting_confirmation', name);
            await advance(confirm(run, approved, env), env);
        }

        assert.deepEqual({ status: run.status, stop_reason: run.stop_reason, model_calls: run.model_calls,
            refund_requests: env.refunds.length, answer: run.answer, events: run.events }, t.expect, name);
        assert.equal(r.queue.length, 0, `${name}：录好的响应应当正好用完`);
    }
});

test('side effects wait for a person', async () => {
    const t = load('refund-approved');
    const env = envFor(t, recorded(t.responses).send);

    const run = await advance(newRun(t.message, 1), env);

    assert.equal(run.status, 'waiting_confirmation');
    assert.equal(run.pending_call.summary, '为课程 ai-app-dev-guide-for-engineers 提交退款申请，原因：买重了');
    assert.deepEqual(env.refunds, []);
});

test('state survives serialization and resumes in another process', async () => {
    const t = load('refund-approved');
    const r = recorded(t.responses);
    const env = envFor(t, r.send);
    const saved = JSON.stringify(await advance(newRun(t.message, 1), env));

    const run = JSON.parse(saved); // 「另一个进程」：只拿到保存的字符串
    await advance(confirm(run, true, env), env);

    assert.equal(run.status, 'completed');
    assert.equal(r.sent.length, 3); // 没有从头再来
    assert.equal(env.refunds.length, 1);
});

test('a failed model call is retried from the saved state', async () => {
    const t = load('refund-approved');
    const r = recorded([t.responses[0], new Error('上游超时'), t.responses[2]]);
    const env = envFor(t, r.send);
    const run = newRun('我买过这门课吗？', 1);

    await assert.rejects(advance(run, env), /上游超时/);
    await advance(run, env);

    assert.equal(run.status, 'completed');
    assert.deepEqual(run.events, ['model', 'tool:lookup_course_purchase', 'model']);
    assert.deepEqual(r.sent[2].input.filter(i => i.type === 'function_call_output').map(i => i.call_id), ['call_1']);
});

test('stops when usage is unknown', async () => {
    const t = load('stop-max-steps');

    const run = await advance(newRun(t.message, 1), envFor(t, recorded([{ ...t.responses[0], usage: null }]).send));

    assert.deepEqual([run.status, run.stop_reason], ['stopped', 'cost_unknown']);
});

test('the tool checks again at execution time', async () => {
    const t = load('refund-approved');
    const env = envFor(t, recorded(t.responses).send);
    const run = await advance(newRun(t.message, 1), env);
    env.refunds.push({ user_id: 1, course_slug: 'ai-app-dev-guide-for-engineers', reason: '别处提交', status: 'pending_review' });

    confirm(run, true, env);

    assert.equal(env.refunds.length, 1);
    assert.deepEqual(JSON.parse(run.input.at(-1).output), { error: '这门课程已经有退款申请' });
});

test('model mistakes become error results', () => {
    assert.deepEqual(parseCall('delete_account', '{}'), { error: '未知工具' });
    assert.deepEqual(parseCall('constructor', '{}'), { error: '未知工具' });
    assert.deepEqual(parseCall('create_refund_request', '{"course_slug":'), { error: '参数不是合法 JSON' });
    assert.deepEqual(parseCall('create_refund_request', JSON.stringify({ course_slug: 'a', reason: 'b', user_id: 9 })), { error: '包含未定义的参数' });
});

test('confirming without a pending call is refused', () => {
    assert.throws(() => confirm(newRun('你好', 1), true, {}), /没有等待确认/);
});
