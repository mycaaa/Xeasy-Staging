<?php

namespace App\Http\Controllers\admin;

use App\Http\Controllers\Controller;
use App\Services\S3Service;
use Illuminate\Http\Request;

/**
 * S3-MGR-01 (19 Dec 2026): the bucket is shared with other applications. This screen lists and changes only Xeasy's own
 * folders (config filesystems.s3_manager_folders); any other path is refused, whatever the request says. Super Admin
 * only (routes). Every change is logged.
 */
class S3TransferController extends Controller
{
    protected $s3Service;

    /** Xeasy's own top folders. */
    public static function folders(): array
    {
        return array_values(array_filter(array_map(fn ($f) => trim((string) $f, '/'), (array) config('filesystems.s3_manager_folders', []))));
    }

    /** Is the path (key, s3:// or https URL) inside one of Xeasy's folders, in Xeasy's bucket? */
    private function inside(?string $raw, bool $allowRoot = false): bool
    {
        $raw = trim((string) $raw);
        if (preg_match('~^s3://([^/]+)/?(.*)$~i', $raw, $m)) {
            if ($m[1] !== (string) config('filesystems.disks.s3.bucket')) {
                return false;
            }
            $raw = $m[2];
        } elseif (preg_match('~^https?://~i', $raw)) {
            $host = (string) parse_url($raw, PHP_URL_HOST);
            $bucket = (string) config('filesystems.disks.s3.bucket');
            $path = ltrim((string) parse_url($raw, PHP_URL_PATH), '/');
            if (! str_starts_with($host, $bucket.'.') && ! str_starts_with($path, $bucket.'/')) {
                return false;   // another bucket or site
            }
        }
        $key = trim($this->s3Service->parseS3Key($raw), '/');
        if ($key === '') {
            return $allowRoot;
        }
        if (str_contains($key, '..')) {
            return false;
        }
        $top = explode('/', $key)[0];

        return in_array($top, self::folders(), true);
    }

    private function refuse(string $what)
    {
        \Illuminate\Support\Facades\Log::warning('S3-MGR-01 refused', ['what' => $what, 'user' => auth()->id()]);

        return response()->json(['success' => false, 'message' => 'Only Xeasy\'s own folders ('.implode(', ', self::folders()).') can be used here.'], 403);
    }

    private function audit(string $action, array $data): void
    {
        \Illuminate\Support\Facades\Log::info('S3-MGR-01 '.$action, $data + ['user' => auth()->id()]);
    }

    public function __construct(S3Service $s3Service)
    {
        $this->s3Service = $s3Service;
    }

    /**
     * Display the S3 Transfer Utility Page.
     */
    public function index(Request $request)
    {
        $bucketName = (string) config('filesystems.disks.s3.bucket') /* S3-SEC-01: no fallback to the live bucket */;
        $region = config('filesystems.disks.s3.region') ?: env('AWS_DEFAULT_REGION', 'ap-south-1');

        return view('admin.s3_transfer.index', compact('bucketName', 'region'));
    }

    /**
     * Handle S3 Transfer Request (Single or Batch).
     */
    public function process(Request $request)
    {
        $mode = $request->input('mode', 'single');
        $actionType = $request->input('action_type', 'copy');
        $isMove = ($actionType === 'move');

        if ($mode === 'batch') {
            $request->validate([
                'batch_text' => 'required|string',
            ]);

            $lines = explode("\n", str_replace("\r", "", $request->input('batch_text')));
            $results = [];
            $successCount = 0;
            $failCount = 0;

            foreach ($lines as $line) {
                $line = trim($line);
                if (empty($line) || str_starts_with($line, '#')) {
                    continue;
                }

                // Format can be: "source => target" OR "source | target" OR "source,target" OR space separated
                $parts = [];
                if (str_contains($line, '=>')) {
                    $parts = explode('=>', $line, 2);
                } elseif (str_contains($line, '|')) {
                    $parts = explode('|', $line, 2);
                } elseif (str_contains($line, ',')) {
                    $parts = explode(',', $line, 2);
                } else {
                    // Try splitting by whitespace if 2 URLs present
                    $parts = preg_split('/\s+/', $line, 2);
                }

                if (count($parts) === 2) {
                    $src = trim($parts[0]);
                    $tgt = trim($parts[1]);
                    $res = ($this->inside($src) && $this->inside($tgt))
                        ? $this->s3Service->transferPath($src, $tgt, $isMove, true)
                        : ['success' => false, 'message' => 'Only Xeasy\'s own folders can be used here.'];
                    if (! empty($res['success'])) {
                        $this->audit($isMove ? 'move' : 'copy', ['from' => $src, 'to' => $tgt]);
                    }
                    $results[] = [
                        'line' => $line,
                        'source' => $src,
                        'target' => $tgt,
                        'result' => $res,
                    ];

                    if (!empty($res['success'])) {
                        $successCount++;
                    } else {
                        $failCount++;
                    }
                } else {
                    $results[] = [
                        'line' => $line,
                        'source' => $line,
                        'target' => '',
                        'result' => ['success' => false, 'message' => 'Invalid line format. Expected "Source => Target".'],
                    ];
                    $failCount++;
                }
            }

            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'mode' => 'batch',
                    'success_count' => $successCount,
                    'fail_count' => $failCount,
                    'results' => $results,
                ]);
            }

            return back()->with('batch_results', [
                'success_count' => $successCount,
                'fail_count' => $failCount,
                'results' => $results,
            ]);
        }

        // Single File or Folder Transfer Mode
        $request->validate([
            'source_path' => 'required|string',
            'target_path' => 'required|string',
        ]);

        $source = $request->input('source_path');
        $target = $request->input('target_path');

        if (! $this->inside($source) || ! $this->inside($target)) {
            if ($request->ajax() || $request->wantsJson()) {
                return $this->refuse('transfer '.$source.' -> '.$target);
            }

            return back()->withInput()->with('error_message', 'Only Xeasy\'s own folders ('.implode(', ', self::folders()).') can be used here.');
        }
        $this->audit($isMove ? 'move' : 'copy', ['from' => $source, 'to' => $target]);
        $result = $this->s3Service->transferPath($source, $target, $isMove, true);

        if ($request->ajax() || $request->wantsJson()) {
            return response()->json($result);
        }

        if ($result['success']) {
            return back()->with('success_result', $result);
        }

        return back()->withInput()->with('error_message', $result['message']);
    }

    /**
     * AJAX Endpoint for Interactive S3 Explorer with Chunk / Pagination Loading.
     */
    public function explore(Request $request)
    {
        $prefix = (string) ($request->input('prefix') ?? '');
        $limit = (int) ($request->input('limit', 50));
        $continuationToken = $request->input('continuation_token');
        $forceRefresh = filter_var($request->input('refresh', false), FILTER_VALIDATE_BOOLEAN);

        if (! $this->inside($prefix, true)) {
            return $this->refuse('explore '.$prefix);
        }
        $data = $this->s3Service->listContentsPaginated($prefix, $limit, $continuationToken, $forceRefresh);
        if (trim($this->s3Service->parseS3Key($prefix), '/') === '' && is_array($data)) {
            // bucket root: only Xeasy's folders, no loose files of other applications
            $keep = self::folders();
            foreach (['folders', 'directories', 'dirs'] as $k) {
                if (isset($data[$k]) && is_array($data[$k])) {
                    $data[$k] = array_values(array_filter($data[$k], function ($d) use ($keep) {
                        $name = is_array($d) ? (string) ($d['name'] ?? $d['path'] ?? $d['prefix'] ?? '') : (string) $d;

                        return in_array(explode('/', trim($name, '/'))[0], $keep, true) || in_array(trim(basename(rtrim($name, '/')), '/'), $keep, true);
                    }));
                }
            }
            foreach (['files', 'objects'] as $k) {
                if (isset($data[$k])) {
                    $data[$k] = [];
                }
            }
            $data['is_truncated'] = false;
            $data['next_token'] = null;
        }

        return response()->json($data);
    }

    /**
     * AJAX Endpoint: Delete File or Folder.
     */
    public function delete(Request $request)
    {
        // S3-MGR-02 (19 Dec 2026, decision): no delete or rename from this screen - claim bills and odometer photos are
        // audit evidence. Open and transfer stay.
        return response()->json(['success' => false, 'message' => 'Delete and rename are switched off on this screen (claim files are audit evidence).'], 403);

        $request->validate([
            'path' => 'required|string',
            'is_folder' => 'nullable|boolean',
        ]);

        $path = $request->input('path');
        $isFolder = filter_var($request->input('is_folder', false), FILTER_VALIDATE_BOOLEAN);
        // a top folder itself (Expense/, xeasy/...) is never deleted from here
        if (! $this->inside($path) || in_array(trim($this->s3Service->parseS3Key($path), '/'), self::folders(), true)) {
            return $this->refuse('delete '.$path);
        }
        $this->audit('delete', ['path' => $path, 'folder' => $isFolder]);

        if ($isFolder) {
            $result = $this->s3Service->deleteFolder($path);
        } else {
            $result = $this->s3Service->deleteFile($path);
        }

        return response()->json($result);
    }

    /**
     * AJAX Endpoint: Rename File or Folder.
     */
    public function rename(Request $request)
    {
        // S3-MGR-02 (19 Dec 2026, decision): no delete or rename from this screen - claim bills and odometer photos are
        // audit evidence. Open and transfer stay.
        return response()->json(['success' => false, 'message' => 'Delete and rename are switched off on this screen (claim files are audit evidence).'], 403);

        $request->validate([
            'old_path' => 'required|string',
            'new_name' => 'required|string',
            'is_folder' => 'nullable|boolean',
        ]);

        $oldPath = $request->input('old_path');
        $newName = $request->input('new_name');
        $isFolder = filter_var($request->input('is_folder', false), FILTER_VALIDATE_BOOLEAN);

        if (! $this->inside($oldPath) || in_array(trim($this->s3Service->parseS3Key($oldPath), '/'), self::folders(), true) || str_contains($newName, '/') || str_contains($newName, '..')) {
            return $this->refuse('rename '.$oldPath);
        }
        $this->audit('rename', ['path' => $oldPath, 'to' => $newName]);
        $result = $this->s3Service->renameItem($oldPath, $newName, $isFolder);

        return response()->json($result);
    }

    /**
     * AJAX Endpoint: Create New Folder.
     */
    public function createFolder(Request $request)
    {
        $request->validate([
            'prefix' => 'nullable|string',
            'folder_name' => 'required|string|max:100',
        ]);

        $prefix = (string) ($request->input('prefix') ?? '');
        $folderName = $request->input('folder_name');

        if (! $this->inside($prefix) || str_contains($folderName, '/') || str_contains($folderName, '..')) {
            return $this->refuse('create folder in '.$prefix);
        }
        $this->audit('create-folder', ['prefix' => $prefix, 'name' => $folderName]);
        $result = $this->s3Service->createFolder($prefix, $folderName);

        return response()->json($result);
    }

    /**
     * AJAX Endpoint: Upload Files to Current S3 Folder.
     */
    public function upload(Request $request)
    {
        $request->validate([
            'prefix' => 'nullable|string',
            'files' => 'required|array',
            'files.*' => 'file|max:51200', // Max 50MB per file
        ]);

        $prefix = (string) ($request->input('prefix') ?? '');
        $files = $request->file('files', []);

        if (! $this->inside($prefix)) {
            return $this->refuse('upload to '.$prefix);
        }
        // S3-MGR-02: an upload never replaces an existing file (that would erase the original)
        $base = trim($this->s3Service->parseS3Key($prefix), '/');
        foreach ($files as $f) {
            $key = ($base !== '' ? $base.'/' : '').$f->getClientOriginalName();
            if (\Illuminate\Support\Facades\Storage::disk('s3')->exists($key)) {
                return response()->json(['success' => false, 'message' => 'A file named '.$f->getClientOriginalName().' is already there; uploads do not replace files. Rename the file first.'], 409);
            }
        }
        $this->audit('upload', ['prefix' => $prefix, 'files' => count($files)]);
        $result = $this->s3Service->uploadToPrefix($prefix, $files);

        return response()->json($result);
    }

    /**
     * AJAX Endpoint: Bulk Delete Files and Folders.
     */
    public function bulkDelete(Request $request)
    {
        // S3-MGR-02 (19 Dec 2026, decision): no delete or rename from this screen - claim bills and odometer photos are
        // audit evidence. Open and transfer stay.
        return response()->json(['success' => false, 'message' => 'Delete and rename are switched off on this screen (claim files are audit evidence).'], 403);

        $request->validate([
            'items' => 'required|array|min:1',
        ]);

        $items = $request->input('items', []);
        foreach ($items as $it) {
            $p = is_array($it) ? (string) ($it['path'] ?? $it['key'] ?? '') : (string) $it;
            if (! $this->inside($p) || in_array(trim($this->s3Service->parseS3Key($p), '/'), self::folders(), true)) {
                return $this->refuse('bulk delete '.$p);
            }
        }
        $this->audit('bulk-delete', ['items' => count($items)]);
        $result = $this->s3Service->bulkDelete($items);

        return response()->json($result);
    }
}
