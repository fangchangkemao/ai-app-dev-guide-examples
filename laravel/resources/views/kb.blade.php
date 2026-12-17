<!doctype html>
<html lang="zh-CN">
<meta charset="utf-8">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>知识库问答示例</title>
{{-- 10-5 RAG 知识库：带引用的问答页。接口是第 6 章的 POST /ai/kb/answer，这里只负责展示。 --}}
<textarea id="question" rows="3" cols="70" maxlength="2000" placeholder="输入问题"></textarea>
<p><button id="ask">提问</button></p>
<p id="status" role="status"></p>
<p id="answer" style="white-space:pre-wrap"></p>
<ol id="citations"></ol>
<script>
const button = document.querySelector('#ask');
const status = document.querySelector('#status');
const answer = document.querySelector('#answer');
const citations = document.querySelector('#citations');
button.onclick = async () => {
    button.disabled = true;
    status.textContent = '正在查找资料';
    answer.textContent = '';
    citations.replaceChildren();
    try {
        const response = await fetch('/ai/kb/answer', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
            },
            body: JSON.stringify({question: document.querySelector('#question').value}),
        });
        const data = await response.json();
        if (!response.ok) throw new Error(data.error ?? `请求失败（HTTP ${response.status}）`);
        // 全部用 textContent 写入：回答和文档名都当作文本，不当作 HTML
        answer.textContent = data.text;
        status.textContent = data.answerable ? '' : '资料不足，未作回答';
        for (const c of data.citations) {
            const item = document.createElement('li');
            item.value = c.number;
            item.textContent = `${c.document}，${c.heading}，第 ${c.start_line}–${c.end_line} 行`;
            citations.append(item);
        }
    } catch (error) {
        status.textContent = error.message;
    } finally {
        button.disabled = false;
    }
};
</script>
