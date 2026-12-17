// EV News Feed article clicks.
//  - Counted on our own server: POST {root}open {id} (EV News Automator, ENA_Votes), stored
//    as unique clickers per article and copied into the sheet's clicks column. Not blockable
//    by ad blockers, unlike GA4.
//  - Still pushed to dataLayer as ev_news_click for GA4 reporting (nothing reads it back).
var ENA_ROOT = (window.enaVotes && window.enaVotes.root) || '/wp-json/ena/v1/';

document.addEventListener('click', function (e) {
    var link = e.target.closest('[data-ev-news-article]');
    if (!link) return;

    if (link.dataset.articleId && window.fetch) {
        // keepalive lets the request finish even if the click navigates this tab away.
        fetch(ENA_ROOT + 'open', {
            method: 'POST',
            credentials: 'same-origin',
            keepalive: true,
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ id: link.dataset.articleId })
        }).catch(function () {});
    }

    var allLinks = document.querySelectorAll('[data-ev-news-article]');
    var position = Array.prototype.indexOf.call(allLinks, link) + 1;

    var url = (link.dataset.url || '').slice(0, 100);
    var source = '';
    try { source = new URL(url).hostname; } catch (err) {}

    window.dataLayer = window.dataLayer || [];
    window.dataLayer.push({
        event: 'ev_news_click',
        article_title: link.dataset.title,
        article_url: url,
        article_source: source,
        article_position: position
    });
});
