const response = await fetch('/ai/summary', {
  method: 'POST',
  headers: {
    'Content-Type': 'application/json',
    'Accept': 'application/json',
    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
  },
  body: JSON.stringify({
    post: '升级后数据库连接失败，已检查端口，但尚未核对环境变量。',
  }),
});
const result = await response.json();
if (!response.ok) throw new Error(result.error ?? '请求失败');
console.log(result.text);
