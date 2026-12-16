foreach ($response['output'] ?? [] as $item) {
    if (($item['type'] ?? null) !== 'message') {
        continue;
    }
    foreach ($item['content'] ?? [] as $part) {
        if (($part['type'] ?? null) === 'refusal') {
            throw new RuntimeException('模型拒绝了本次请求');
        }
        if (($part['type'] ?? null) === 'output_text') {
            $text .= $part['text'] ?? '';
        }
    }
}
