<!doctype html>
<html lang="zh-CN">
<meta charset="utf-8">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>帖子摘要示例</title>
<textarea id="post" rows="8" cols="70" maxlength="10000" placeholder="粘贴测试帖子"></textarea>
<p><button id="generate">生成流式摘要</button> <button id="stop" disabled>停止</button></p>
<p id="status" role="status"></p>
<pre id="result" style="white-space:pre-wrap"></pre>
<script>
const button = document.querySelector('#generate');
const stop = document.querySelector('#stop');
const result = document.querySelector('#result');
const status = document.querySelector('#status');
let controller;
stop.onclick = () => controller?.abort();
button.onclick = async () => {
    button.disabled = true;
    stop.disabled = false;
    result.textContent = '';
    status.textContent = '正在生成';
    controller = new AbortController();
    let terminal = false;
    let reader;
    try {
        const response = await fetch('/ai/summary/stream', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/x-ndjson, application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
            },
            body: JSON.stringify({post: document.querySelector('#post').value}),
            signal: controller.signal,
        });
        if (!response.ok || !response.body || !response.headers.get('content-type')?.includes('application/x-ndjson')) {
            throw new Error(`请求失败（HTTP ${response.status}），请检查登录、输入或稍后重试。`);
        }
        reader = response.body.getReader();
        const decoder = new TextDecoder();
        let buffer = '';
        function consume(text) {
            buffer += text;
            let position;
            while ((position = buffer.indexOf('\n')) >= 0) {
                const line = buffer.slice(0, position);
                buffer = buffer.slice(position + 1);
                if (!line.trim()) continue;
                const event = JSON.parse(line);
                if (event.type === 'delta') result.textContent += event.text;
                if (event.type === 'error') throw new Error(event.message);
                if (event.type === 'done') terminal = true;
            }
        }
        while (true) {
            const {value, done} = await reader.read();
            if (done) break;
            consume(decoder.decode(value, {stream: true}));
        }
        consume(decoder.decode());
        if (buffer.trim() || !terminal) throw new Error('连接中断，摘要未完成。');
        status.textContent = '已完成';
    } catch (error) {
        status.textContent = error.name === 'AbortError' ? '已停止，当前内容可能不完整。' : error.message;
    } finally {
        await reader?.cancel().catch(() => {});
        button.disabled = false;
        stop.disabled = true;
    }
};
</script>
</html>
