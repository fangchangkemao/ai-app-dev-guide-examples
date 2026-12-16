$response = Http::withToken($this->key())
    ->acceptJson()
    ->connectTimeout(5)
    ->timeout(90)
    ->post('https://api.openai.com/v1/responses', $this->payload($post));

$response->throw();
$data = $response->json();
// 确认 $data 是数组后再提取文本；其余返回字段见文末完整代码
return [
    'text' => ResponseText::extract($data),
];
