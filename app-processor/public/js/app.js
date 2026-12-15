$(function () {
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || '';
    let assets = [];
    let refreshing = false;

    const statuses = [
        'PENDING',
        'PROCESSING',
        'COMPLETED',
        'FAILED'
    ];

    const statusColors = {
        PENDING: 'warning',
        PROCESSING: 'primary',
        COMPLETED: 'success',
        FAILED: 'danger'
    };

    function formatSize(bytes) {
        if (bytes < 1024) {
            return bytes + ' B';
        }

        if (bytes < 1024 * 1024) {
            return (bytes / 1024).toFixed(1) + ' KB';
        }

        return (bytes / (1024 * 1024))
            .toFixed(2) + ' MB';
    }

    function assetIcon(mimeType) {
        if (mimeType.startsWith('image/')) {
            return '🖼️';
        }

        if (mimeType.startsWith('audio/')) {
            return '🎵';
        }

        return '📄';
    }

    function showMessage(message, type) {
        $('#uploadMessage')
            .empty()
            .append(
                $('<div>')
                    .addClass('alert alert-' + type)
                    .text(message)
            );
    }

    function updateStatistics(total) {
        $('#totalCount').text(total);

        statuses.forEach(function (status) {
            $.getJSON('status.php', {
                status: status,
                limit: 1
            }).done(function (response) {
                $('#' + status.toLowerCase() + 'Count')
                    .text(response.pagination.total);
            });
        });
    }

    function renderAssets() {
        const container = $('#assetList');

        const query = $('#searchInput')
            .val()
            .trim()
            .toLowerCase();

        const selectedStatus = $('#statusFilter').val();

        container.empty();

        const filtered = assets.filter(function (asset) {
            const matchesName =
                asset.original_filename
                    .toLowerCase()
                    .includes(query);

            const matchesStatus =
                !selectedStatus ||
                asset.status === selectedStatus;

            return matchesName && matchesStatus;
        });

        if (filtered.length === 0) {
            container.append(
                $('<div>')
                    .addClass('col-12 empty-state')
                    .text('No matching assets found.')
            );

            return;
        }

        filtered.forEach(function (asset) {
            const column = $('<div>')
                .addClass('col-md-6 col-lg-4');

            const card = $('<article>')
                .addClass('asset-card');

            const header = $('<div>')
                .addClass(
                    'd-flex justify-content-between ' +
                    'align-items-center mb-3'
                );

            header.append(
                $('<span>')
                    .addClass('asset-icon')
                    .text(assetIcon(asset.mime_type))
            );

            header.append(
                $('<span>')
                    .addClass(
                        'badge text-bg-' +
                        (statusColors[asset.status]
                            || 'secondary')
                    )
                    .text(asset.status)
            );

            card.append(header);

            card.append(
                $('<h5>').text(asset.original_filename)
            );

            card.append(
                $('<p>')
                    .addClass('small text-secondary')
                    .text(
                        asset.mime_type +
                        ' · ' +
                        formatSize(asset.file_size)
                    )
            );

            card.append(
                $('<p>')
                    .addClass('small text-secondary')
                    .text(
                        'Uploaded: ' +
                        new Date(asset.created_at)
                            .toLocaleString()
                    )
            );

            if (asset.status === 'PROCESSING') {
                card.append(
                    $('<div>')
                        .addClass('progress mb-3')
                        .append(
                            $('<div>')
                                .addClass(
                                    'progress-bar ' +
                                    'progress-bar-striped ' +
                                    'progress-bar-animated'
                                )
                                .css('width', '100%')
                                .text('Processing...')
                        )
                );
            }

            if (asset.summary) {
                card.append(
                    $('<h6>').text('Summary')
                );

                card.append(
                    $('<p>')
                        .addClass('asset-summary')
                        .text(asset.summary)
                );
            }

            if (asset.transcription) {
                card.append(
                    $('<h6>').text('Transcription')
                );

                card.append(
                    $('<p>')
                        .addClass('asset-summary')
                        .text(asset.transcription)
                );
            }

            if (asset.status === 'FAILED') {
                card.append(
                    $('<p>')
                        .addClass('small text-danger')
                        .text(
                            'Processing failed after ' +
                            asset.retry_count +
                            ' retries.'
                        )
                );
            }

            if (
                asset.metadata &&
                Object.keys(asset.metadata).length > 0
            ) {
                const details = $('<details>');

                details.append(
                    $('<summary>').text('View metadata')
                );

                details.append(
                    $('<pre>').text(
                        JSON.stringify(
                            asset.metadata,
                            null,
                            2
                        )
                    )
                );

                card.append(details);
            }

            column.append(card);
            container.append(column);
        });
    }

    function refreshAssets() {
        if (refreshing) {
            return;
        }

        refreshing = true;

        $.getJSON('status.php', {
            limit: 100
        })
        .done(function (response) {
            assets = response.assets;

            renderAssets();

            updateStatistics(
                response.pagination.total
            );

            $('#refreshStatus').text(
                'Updated: ' +
                new Date().toLocaleTimeString()
            );
        })
        .fail(function () {
            $('#refreshStatus').text(
                'Connection unavailable — retrying'
            );
        })
        .always(function () {
            refreshing = false;
        });
    }

    $('#searchInput').on('input', renderAssets);
    $('#statusFilter').on('change', renderAssets);

    $('#uploadForm').on('submit', function (event) {
        event.preventDefault();

        const file = $('#assetFile')[0].files[0];

        if (!file) {
            showMessage('Select a file first.', 'warning');
            return;
        }

        if (file.size > 20 * 1024 * 1024) {
            showMessage(
                'Maximum file size is 20 MB.',
                'danger'
            );

            return;
        }

        const formData = new FormData();

        formData.append('file', file);

        $('#uploadButton')
            .prop('disabled', true)
            .text('Uploading...');

        $('#uploadMessage').empty();

        $('#uploadProgress').removeClass('d-none');

        $('#progressBar')
            .css('width', '0%')
            .text('0%');

        $.ajax({
            url: 'upload.php',
            method: 'POST',
            data: formData,
            contentType: false,
            processData: false,
            dataType: 'json',
            headers: { 'X-CSRF-Token': csrfToken },

            xhr: function () {
                const xhr = $.ajaxSettings.xhr();

                xhr.upload.addEventListener(
                    'progress',
                    function (event) {
                        if (event.lengthComputable) {
                            const percent = Math.round(
                                event.loaded /
                                event.total * 100
                            );

                            $('#progressBar')
                                .css(
                                    'width',
                                    percent + '%'
                                )
                                .text(percent + '%');
                        }
                    }
                );

                return xhr;
            },

            success: function (response) {
                showMessage(
                    response.message,
                    'success'
                );

                $('#uploadForm')[0].reset();

                refreshAssets();
            },

            error: function (xhr) {
                const message =
                    xhr.responseJSON?.error ||
                    'Upload failed. Please try again.';

                showMessage(message, 'danger');
            },

            complete: function () {
                $('#uploadButton')
                    .prop('disabled', false)
                    .text('Upload Asset');

                $('#uploadProgress').addClass('d-none');
            }
        });
    });

    refreshAssets();

    setInterval(refreshAssets, 3000);
});
