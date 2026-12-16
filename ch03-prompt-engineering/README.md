# 第 3 章 面向开发者的 Prompt Engineering

| 文章 | 代码 / 文本 | 测试 |
|---|---|---|
| 3-1 Prompt 的基本结构 | `prompts/3-1.first-prompt.txt` | — |
| 3-2 如何写稳定的 Prompt | `prompts/3-2.result-rules.txt`；`fitsCard()` 在 `laravel/app/Prompts/helpers.php` | `tests/Feature/Ch03/PromptHelpersTest.php` |
| 3-3 Few-shot | `prompts/3-3.few-shot.txt` | — |
| 3-4 Context Engineering | `prompts/3-4.rules.txt`；`laravel/app/Support/ThreadMaterial.php`（按文中规则选材料，文章无代码） | `tests/Unit/Ch03/ThreadMaterialTest.php` |
| 3-5 Prompt 模板化 | `buildSummaryPrompt()` 在 `laravel/app/Prompts/helpers.php`；`laravel/app/Services/ThreadSummary.php`（「把模板接回应用」，文章无代码） | `PromptHelpersTest.php`、`tests/Feature/Ch03/ThreadSummaryTest.php` |
| 3-6 Prompt 测试 | `testset.json`（文中 A～F 六条） | `tests/Feature/Ch03/PromptTestSetTest.php` |
| 3-7 Prompt 常见错误 | `prompts/3-7.instruction-before.txt`、`3-7.instruction-after.txt` | — |

`prompts/` 里是文章中可以直接复制到对话窗口的文本，没有对应的自动化测试：它们的效果只能靠请求真实模型并人工对照来判断，本仓库的测试不请求模型。
