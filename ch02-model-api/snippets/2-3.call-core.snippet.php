$response = Http::withToken($this->key())
    ->acceptJson()
    ->connectTimeout(5)
    ->timeout(90)
    ->post('https://api.openai.com/v1/responses', $this->payload($post));

$response->throw();
$data = $response->json();

return [
    'text' => ResponseText::extract($data),
    // response_id、model、usage 等其余字段见文末完整代码
];
