// EV News Feed vote buttons — counted on our own server (EV News Automator, ENA_Votes REST API).
//
// Counts and "which way did I vote" both come from the server, so they're real time, can't be
// blocked by ad blockers, and survive Safari's 7-day cap on script-set cookies: the only
// client state is the server-set HttpOnly voter cookie (ena_vid), which JS never touches.
//
//   page load → GET  {root}votes?ids=…   → live counts + this visitor's votes
//   click     → POST {root}vote {id,dir} → optimistic UI, reconciled with the response
//
// GA4 events (ev_news_upvote / ev_news_downvote) are still pushed to dataLayer for reporting,
// but nothing reads them back any more.

(function () {
    var ROOT = (window.enaVotes && window.enaVotes.root) || '/wp-json/ena/v1/';
    // Pre-1.4.0 client-side vote cookies — no longer used, removed on the next feed visit.
    var LEGACY_COOKIES = ['ev_news_v', 'ev_news_votes'];

    function upButtons() {
        return document.querySelectorAll('[data-ev-news-upvote][data-article-id]');
    }

    function buttons(articleId, dir) {
        var attr = dir === 'up' ? 'data-ev-news-upvote' : 'data-ev-news-downvote';
        return document.querySelectorAll('[' + attr + '][data-article-id="' + articleId + '"]');
    }

    // Fills the button circle solid + disables it (voted) or restores the default grey.
    function setVoted(btn, voted) {
        var solidClass = btn.hasAttribute('data-ev-news-upvote') ? 'bg-brand-green' : 'bg-brand-red';
        btn.disabled = voted;
        btn.classList.toggle(solidClass, voted);
        btn.classList.toggle('bg-brand-solidgrey', !voted);
    }

    function setCount(articleId, dir, value) {
        buttons(articleId, dir).forEach(function (btn) {
            var span = btn.querySelector('[data-vote-count="' + dir + '"]');
            if (span) span.textContent = Math.max(0, value | 0);
        });
    }

    function getCount(articleId, dir) {
        var btn = buttons(articleId, dir)[0];
        var span = btn && btn.querySelector('[data-vote-count="' + dir + '"]');
        return span ? parseInt(span.textContent, 10) || 0 : 0;
    }

    function currentVote(articleId) {
        var up = buttons(articleId, 'up')[0];
        var down = buttons(articleId, 'down')[0];
        if (up && up.disabled) return 'up';
        if (down && down.disabled) return 'down';
        return null;
    }

    // Applies one article's state: counts {up, down} and the visitor's vote ('up'|'down'|null).
    function render(articleId, up, down, mine) {
        setCount(articleId, 'up', up);
        setCount(articleId, 'down', down);
        buttons(articleId, 'up').forEach(function (b) { setVoted(b, mine === 'up'); });
        buttons(articleId, 'down').forEach(function (b) { setVoted(b, mine === 'down'); });
    }

    function pushEvent(eventName, btn) {
        window.dataLayer = window.dataLayer || [];
        window.dataLayer.push({
            event: eventName,
            article_title: btn.dataset.title,
            article_url: (btn.dataset.articleUrl || '').slice(0, 100),
            article_id: btn.dataset.articleId
        });
    }

    function request(method, path, body) {
        return fetch(ROOT + path, {
            method: method,
            credentials: 'same-origin',
            headers: body ? { 'Content-Type': 'application/json' } : {},
            body: body ? JSON.stringify(body) : undefined
        }).then(function (res) {
            if (!res.ok) throw new Error('HTTP ' + res.status);
            return res.json();
        });
    }

    // Page load: replace the server-rendered (snapshot) counts with live ones and mark the
    // visitor's votes. If this call fails, the rendered counts simply stay as they are.
    function hydrate() {
        var ids = {};
        upButtons().forEach(function (btn) { ids[btn.dataset.articleId] = true; });
        var list = Object.keys(ids);
        if (!list.length) return; // script is enqueued site-wide; only act on feed pages

        LEGACY_COOKIES.forEach(function (name) {
            if (document.cookie.indexOf(name + '=') !== -1) {
                document.cookie = name + '=; path=/; max-age=0; SameSite=Lax';
            }
        });

        request('GET', 'votes?ids=' + list.join(',')).then(function (data) {
            var counts = data.counts || {};
            var mine = data.mine || {};
            list.forEach(function (id) {
                var c = counts[id] || { up: 0, down: 0 };
                render(id, c.up, c.down, mine[id] || null);
            });
        }).catch(function () { /* keep server-rendered counts */ });
    }

    document.addEventListener('click', function (e) {
        var upBtn = e.target.closest('[data-ev-news-upvote]');
        var downBtn = e.target.closest('[data-ev-news-downvote]');
        var btn = upBtn || downBtn;
        if (!btn || btn.disabled) return;

        var dir = upBtn ? 'up' : 'down';
        var id = btn.dataset.articleId;
        var prev = currentVote(id);
        if (prev === dir) return;

        // Optimistic update; remember the previous state to roll back on failure.
        var before = { up: getCount(id, 'up'), down: getCount(id, 'down'), mine: prev };
        var next = { up: before.up, down: before.down };
        if (prev) next[prev] -= 1;
        next[dir] += 1;
        render(id, next.up, next.down, dir);

        request('POST', 'vote', { id: id, dir: dir }).then(function (data) {
            render(id, data.up, data.down, data.mine);
            if (data.changed) pushEvent(dir === 'up' ? 'ev_news_upvote' : 'ev_news_downvote', btn);
        }).catch(function () {
            render(id, before.up, before.down, before.mine);
        });
    });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', hydrate);
    } else {
        hydrate();
    }
})();
