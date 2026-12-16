$prompt = buildSummaryPrompt(
    '订单支付后仍显示待支付。',
    ['清缓存没用。', '改完回调地址，新订单正常，旧订单还没处理。']
);
echo $prompt['input'];
