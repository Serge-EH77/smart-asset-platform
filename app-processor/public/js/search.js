'use strict';
document.addEventListener('DOMContentLoaded', () => {
    const form = document.getElementById('semanticSearchForm');
    if (!form) return;
    const mode = document.getElementById('semanticMode');
    const query = document.getElementById('semanticQuery');
    const image = document.getElementById('semanticImage');
    const submit = document.getElementById('semanticSubmit');
    const message = document.getElementById('semanticMessage');
    const results = document.getElementById('semanticResults');
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || '';
    function sync() {
        const isImage = mode.value === 'image';
        query.hidden = isImage;
        query.disabled = isImage;
        query.required = !isImage;
        query.maxLength = mode.value === 'cross' ? 500 : 2000;
        image.hidden = !isImage;
        image.required = isImage;
        image.disabled = !isImage;
    }
    mode.addEventListener('change', sync);
    sync();
    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        submit.disabled = true;
        results.replaceChildren();
        message.textContent = 'Searching with AWS Bedrock…';
        try {
            const response = await fetch('search.php', {method: 'POST', body: new FormData(form), headers: {'X-CSRF-Token': csrfToken}});
            const data = await response.json();
            if (!response.ok) throw new Error(data.error || 'Search failed');
            message.textContent = data.assets.length + ' results ranked by cosine similarity';
            for (const asset of data.assets) {
                const card = document.createElement('article');
                card.className = 'asset-card mb-2';
                const title = document.createElement('h5');
                title.textContent = asset.original_filename;
                const score = document.createElement('p');
                score.className = 'small text-secondary';
                score.textContent = asset.mime_type + ' · Similarity ' + asset.similarity.toFixed(3);
                const summary = document.createElement('p');
                summary.className = 'asset-summary';
                summary.textContent = asset.summary || '';
                card.append(title, score, summary);
                results.append(card);
            }
        } catch (error) {
            message.textContent = error.message || 'Search failed';
        } finally {
            submit.disabled = false;
        }
    });
});
