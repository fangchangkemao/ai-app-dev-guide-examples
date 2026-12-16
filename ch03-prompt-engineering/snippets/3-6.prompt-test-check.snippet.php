$p = buildSummaryPrompt('无法登录', ['手机已恢复，桌面仍失败']);
$data = json_decode($p['input'], true, 512, JSON_THROW_ON_ERROR);
if ($data['updates'] !== ['手机已恢复，桌面仍失败']) {
    throw new RuntimeException('D 的补充丢失或被改写');
}
