<?php

namespace App\Http\Controllers;

use App\Exceptions\StructuredOutputException;
use App\Services\InstallIssueExtractor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

final class InstallIssueController extends Controller
{
    public function __invoke(Request $request, InstallIssueExtractor $extractor)
    {
        $validated = $request->validate(['post' => ['required', 'string', 'max:10000']]);

        try {
            return response()->json(['issue' => $extractor->extract($validated['post'])]);
        } catch (StructuredOutputException $error) {
            // 记录是哪一层没通过；errors 是本仓库自己生成的说明，不含帖子或上游正文
            Log::warning('ai.install-issue.rejected', ['reason' => $error->reason, 'errors' => $error->errors]);
        } catch (Throwable $error) {
            Log::warning('ai.install-issue.failed', ['exception_type' => get_class($error)]);
        }

        return response()->json(['error' => '暂时无法整理这篇帖子，请稍后重试。'], 502);
    }
}
