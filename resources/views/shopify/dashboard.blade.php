<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Shopify Export &amp; Import</title>
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            background: #f8fafc;
            color: #0f172a;
            line-height: 1.5;
        }
        .container {
            max-width: 960px;
            margin: 36px auto;
            padding: 0 20px 48px;
        }
        .header {
            margin-bottom: 24px;
        }
        .header h1 {
            margin: 0 0 4px;
            font-size: 24px;
        }
        .header p {
            margin: 0;
            font-size: 14px;
            color: #64748b;
        }
        .alert {
            padding: 14px 16px;
            border-radius: 8px;
            margin-bottom: 20px;
            font-size: 14px;
        }
        .alert-success {
            background: #ecfdf5;
            border: 1px solid #a7f3d0;
            color: #065f46;
        }
        .alert-warning {
            background: #fffbeb;
            border: 1px solid #fde68a;
            color: #92400e;
        }
        .alert-danger {
            background: #fef2f2;
            border: 1px solid #fecaca;
            color: #991b1b;
        }
        .alert pre {
            margin: 10px 0 0;
            padding: 10px;
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 6px;
            font-size: 12px;
            overflow-x: auto;
        }
        .download-bar {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin-top: 10px;
        }
        .grid {
            display: grid;
            grid-template-columns: 1fr;
            gap: 20px;
            margin-bottom: 24px;
        }
        @media (min-width: 780px) {
            .grid {
                grid-template-columns: 1fr 1fr;
            }
        }
        .card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            padding: 20px;
        }
        .card h2 {
            margin: 0 0 6px;
            font-size: 18px;
        }
        .card p.sub {
            margin: 0 0 18px;
            font-size: 13px;
            color: #64748b;
        }
        .field {
            margin-bottom: 14px;
        }
        .field label {
            display: block;
            font-size: 13px;
            font-weight: 600;
            margin-bottom: 6px;
            color: #334155;
        }
        input[type="file"] {
            width: 100%;
            font-size: 13px;
            padding: 8px;
            border: 1px dashed #cbd5e1;
            border-radius: 6px;
            background: #f8fafc;
        }
        .btn-row {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
        }
        .btn {
            display: inline-block;
            border: none;
            border-radius: 6px;
            padding: 10px 16px;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
            text-decoration: none;
        }
        .btn:disabled {
            opacity: 0.6;
            cursor: wait;
        }
        .btn-green { background: #10b981; color: #ffffff; }
        .btn-green:hover { background: #059669; }
        .btn-blue { background: #2563eb; color: #ffffff; }
        .btn-blue:hover { background: #1d4ed8; }
        .btn-outline {
            background: #ffffff;
            color: #0f172a;
            border: 1px solid #cbd5e1;
            padding: 6px 12px;
            font-size: 13px;
        }
        .btn-outline:hover { background: #f1f5f9; }
        .divider {
            border-top: 1px solid #e2e8f0;
            margin: 20px 0;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13px;
        }
        th, td {
            text-align: left;
            padding: 10px 8px;
            border-bottom: 1px solid #e2e8f0;
        }
        th {
            color: #64748b;
            font-size: 12px;
            text-transform: uppercase;
        }
        tr:last-child td { border-bottom: none; }
    </style>
</head>
<body>
<div class="container">
    <div class="header">
        <h1>Shopify Export &amp; Import</h1>
        <p>Store: <strong>{{ $store }}</strong></p>
    </div>

    @if (session('status'))
        <div class="alert alert-success">
            <div>{{ session('status') }}</div>
            @if (session('exported_files'))
                <div class="download-bar">
                    @foreach (session('exported_files') as $index => $file)
                        <a
                            href="{{ route('shopify.csv.download', ['filename' => $file]) }}"
                            class="btn btn-outline {{ $index === 0 ? 'js-auto-download' : '' }}"
                        >
                            Save {{ $file }}
                        </a>
                    @endforeach
                </div>
            @endif
        </div>
    @endif

    @if (session('warning') || session('error'))
        <div class="alert {{ session('error') ? 'alert-danger' : 'alert-warning' }}">
            <div><strong>{{ session('error') ?? session('warning') }}</strong></div>

            @if (session('import_error_summary'))
                <div style="margin-top: 10px;">
                    <strong>Failure Reasons:</strong>
                    <ul style="margin: 6px 0 0 18px; padding: 0;">
                        @foreach (session('import_error_summary') as $reason => $count)
                            <li>{{ $reason }} <strong>({{ $count }} {{ $count === 1 ? 'row' : 'rows' }})</strong></li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @if (session('import_errors'))
                <details style="margin-top: 10px;" open>
                    <summary style="cursor: pointer; font-weight: 600;">Show failed row details (first {{ count(session('import_errors')) }})</summary>
                    <div style="max-height: 260px; overflow-y: auto; margin-top: 8px; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 6px; color: #0f172a;">
                        <table>
                            <thead>
                            <tr>
                                <th>Row</th>
                                <th>Title</th>
                                <th>Handle</th>
                                <th>Field</th>
                                <th>Error Reason</th>
                            </tr>
                            </thead>
                            <tbody>
                            @foreach (session('import_errors') as $err)
                                <tr>
                                    <td>#{{ $err['line'] ?? '?' }}</td>
                                    <td>{{ ($err['title'] ?? '') !== '' ? $err['title'] : '-' }}</td>
                                    <td><code>{{ ($err['handle'] ?? '') !== '' ? $err['handle'] : '-' }}</code></td>
                                    <td>{{ ($err['field'] ?? '') !== '' ? $err['field'] : '-' }}</td>
                                    <td>{{ $err['message'] ?? json_encode($err) }}</td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                </details>
            @endif
        </div>
    @endif

    @if ($errors->any())
        <div class="alert alert-danger">{{ $errors->first() }}</div>
    @endif

    <div class="grid">
        {{-- EXPORT --}}
        <div class="card">
            <h2>Export from Shopify</h2>
            <p class="sub">Click a button to export from Shopify and save CSV files to your computer.</p>

            <form method="POST" action="{{ route('shopify.export') }}" class="js-busy-form">
                @csrf
                <div class="btn-row">
                    <button type="submit" name="type" value="collections" class="btn btn-green">
                        Export Collections
                    </button>
                    <button type="submit" name="type" value="blogs" class="btn btn-blue">
                        Export Blogs &amp; Articles
                    </button>
                </div>
            </form>
        </div>

        {{-- IMPORT --}}
        <div class="card">
            <h2>Import CSV to Shopify</h2>
            <p class="sub">Choose CSV file(s) from your computer to import into Shopify.</p>

            <form method="POST" action="{{ route('shopify.import') }}" enctype="multipart/form-data" class="js-busy-form">
                @csrf
                <input type="hidden" name="import_type" value="collections">

                <div class="field">
                    <label for="collections_file">Collections CSV *</label>
                    <input type="file" id="collections_file" name="collections_file" accept=".csv" required>
                </div>

                <div class="field">
                    <label for="products_file">Collection Products CSV (Optional)</label>
                    <input type="file" id="products_file" name="products_file" accept=".csv">
                </div>

                <button type="submit" class="btn btn-green">Import Collections</button>
            </form>

            <div class="divider"></div>

            <form method="POST" action="{{ route('shopify.import') }}" enctype="multipart/form-data" class="js-busy-form">
                @csrf
                <input type="hidden" name="import_type" value="blogs">

                <div class="field">
                    <label for="blogs_file">Blogs CSV *</label>
                    <input type="file" id="blogs_file" name="blogs_file" accept=".csv" required>
                </div>

                <div class="field">
                    <label for="articles_file">Articles CSV (Optional)</label>
                    <input type="file" id="articles_file" name="articles_file" accept=".csv">
                </div>

                <button type="submit" class="btn btn-blue">Import Blogs &amp; Articles</button>
            </form>
        </div>
    </div>

    {{-- SAVED EXPORT CSV FILES --}}
    <div class="card">
        <h2>Exported CSV Files</h2>
        <p class="sub">Click <strong>Save to Computer</strong> to download any exported CSV file.</p>

        @if (empty($csvFiles))
            <p class="sub">No CSV files yet. Click an Export button above to create them.</p>
        @else
            <table>
                <thead>
                <tr>
                    <th>File</th>
                    <th>Size</th>
                    <th>Created</th>
                    <th></th>
                </tr>
                </thead>
                <tbody>
                @foreach ($csvFiles as $file)
                    <tr>
                        <td>{{ $file['name'] }}</td>
                        <td>{{ $file['size'] }}</td>
                        <td>{{ $file['modified'] }}</td>
                        <td style="text-align:right;">
                            <a href="{{ route('shopify.csv.download', ['filename' => $file['name']]) }}" class="btn btn-outline">
                                Save to Computer
                            </a>
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
    </div>
</div>

<script>
    document.querySelectorAll('.js-busy-form').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            const btn = event.submitter;
            if (btn) {
                btn.textContent = 'Processing...';
                setTimeout(function () { btn.disabled = true; }, 0);
            }
        });
    });

    const autoDownload = document.querySelector('.js-auto-download');
    if (autoDownload) {
        const link = document.createElement('a');
        link.href = autoDownload.href;
        link.download = '';
        document.body.appendChild(link);
        link.click();
        link.remove();
    }
</script>
</body>
</html>
