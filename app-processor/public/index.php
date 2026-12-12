<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport"
          content="width=device-width, initial-scale=1">

    <title>SmartAsset | Dashboard</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          rel="stylesheet">

    <link rel="stylesheet" href="css/app.css">
</head>

<body>

<nav class="navbar navbar-dark bg-dark px-4 py-3">
    <a class="navbar-brand fw-bold" href="/">
        SmartAsset
    </a>

    <span class="text-light small">
        Multimodal Asset Management
    </span>
</nav>

<main class="container py-4">

    <div class="mb-4">
        <h1 class="fw-bold">Asset Dashboard</h1>
        <p class="text-secondary">
            Upload, process and manage your digital assets.
        </p>
    </div>

    <div class="row g-3 mb-4">

        <div class="col-6 col-lg">
            <div class="stat-card">
                <span>Total Assets</span>
                <h2 id="totalCount">—</h2>
            </div>
        </div>

        <div class="col-6 col-lg">
            <div class="stat-card">
                <span>Pending</span>
                <h2 id="pendingCount"
                    class="text-warning">—</h2>
            </div>
        </div>

        <div class="col-6 col-lg">
            <div class="stat-card">
                <span>Processing</span>
                <h2 id="processingCount"
                    class="text-primary">—</h2>
            </div>
        </div>

        <div class="col-6 col-lg">
            <div class="stat-card">
                <span>Completed</span>
                <h2 id="completedCount"
                    class="text-success">—</h2>
            </div>
        </div>

        <div class="col-6 col-lg">
            <div class="stat-card">
                <span>Failed</span>
                <h2 id="failedCount"
                    class="text-danger">—</h2>
            </div>
        </div>

    </div>

    <section class="panel mb-4">

        <h4 class="fw-semibold">Upload an asset</h4>

        <p class="text-secondary small">
            Supported formats: JPEG, PNG, WebP,
            PDF, MP3 and WAV. Maximum: 20 MB (4 MiB for AI PDF analysis).
        </p>

        <form id="uploadForm">

            <div class="input-group">
                <input type="file"
                       class="form-control"
                       id="assetFile"
                       name="file"
                       accept=".jpg,.jpeg,.png,.webp,.pdf,.mp3,.wav"
                       required>

                <button type="submit"
                        id="uploadButton"
                        class="btn btn-primary">
                    Upload Asset
                </button>
            </div>

        </form>

        <div id="uploadProgress"
             class="progress mt-3 d-none">

            <div id="progressBar"
                 class="progress-bar"
                 role="progressbar"
                 style="width: 0%">
                0%
            </div>

        </div>

        <div id="uploadMessage"
             class="mt-3"
             role="status"></div>

    </section>

    <section class="panel mb-4">

        <h4 class="fw-semibold">Find assets</h4>

        <div class="row g-3">

            <div class="col-md-8">
                <input type="search"
                       id="searchInput"
                       class="form-control"
                       placeholder="Filter displayed assets by filename...">
            </div>

            <div class="col-md-4">
                <select id="statusFilter"
                        class="form-select">
                    <option value="">All statuses</option>
                    <option value="PENDING">Pending</option>
                    <option value="PROCESSING">Processing</option>
                    <option value="COMPLETED">Completed</option>
                    <option value="FAILED">Failed</option>
                </select>
            </div>

        </div>

        <p class="small text-secondary mt-2 mb-0">
            Use AI semantic search below to search asset content.
        </p>

    </section>

    <section class="panel mb-4" aria-labelledby="semanticHeading">
        <h4 id="semanticHeading" class="fw-semibold">AI semantic search</h4>
        <p class="small text-secondary">Search analyzed content or use a query image to find related assets. Requires real AI processing.</p>
        <form id="semanticSearchForm" class="row g-2">
            <div class="col-md-4">
                <label for="semanticMode" class="form-label">Search method</label>
                <select id="semanticMode" name="mode" class="form-select">
                    <option value="text">Text semantic search</option>
                    <option value="cross">Text-to-multimodal search</option>
                    <option value="image">Image-to-assets search</option>
                </select>
            </div>
            <div class="col-md-6">
                <label for="semanticQuery" class="form-label">Search query</label>
                <input id="semanticQuery" name="q" type="search" class="form-control" placeholder="e.g. a server rack with cables">
                <input id="semanticImage" name="image" type="file" class="form-control" accept="image/jpeg,image/png,image/webp" aria-label="Query image" hidden>
            </div>
            <div class="col-md-2 d-flex align-items-end">
                <button id="semanticSubmit" type="submit" class="btn btn-primary w-100">Search</button>
            </div>
        </form>
        <p id="semanticMessage" role="status" class="small text-secondary mt-3"></p>
        <div id="semanticResults"></div>
    </section>

    <section>

        <div class="d-flex justify-content-between
                    align-items-center mb-3">

            <h4 class="fw-semibold mb-0">Your assets</h4>

            <span id="refreshStatus"
                  class="small text-secondary">
                Connecting...
            </span>

        </div>

        <div id="assetList" class="row g-3">

            <div class="col-12 text-center py-5">
                Loading assets...
            </div>

        </div>

    </section>

</main>

<footer class="container text-center
               text-secondary small py-4">
    SmartAsset Management Platform
</footer>

<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
<script src="js/app.js"></script>

<script src="js/search.js"></script>
</body>
</html>
