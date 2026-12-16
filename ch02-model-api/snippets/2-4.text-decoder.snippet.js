const decoder = new TextDecoder();
let buffer = '';
// value 来自 response.body.getReader().read()
buffer += decoder.decode(value, {stream: true});
// 从 buffer 中逐个取出以换行结束的完整 JSON；残余留给下一轮。
