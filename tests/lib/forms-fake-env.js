/*
 * A fake fetch for the Forms screen browser tests. window.__editors maps "action|builtin|field|id" to
 * editor HTML; window.__replies[action] is the answer to a POST (an object, a string, unset for
 * {ok: "Saved"}, 'reject' for a network failure, or 'hold' to wait for window.__release(answer)). Every POST is logged in window.__posts as {action, body}, every GET in window.__gets as
 * {action, after: the number of POSTs before it}; setJsMessage calls in window.__msgs; script errors in window.__errors.
 */
(function () {
    window.__errors = [];
    window.__posts = [];
    window.__gets = [];
    window.__msgs = [];
    window.__replies = {};
    window.__editors = window.__editors || {};
    window.addEventListener('error', function (e) { window.__errors.push(String(e.message)); });
    window.addEventListener('unhandledrejection', function (e) { window.__errors.push(String(e.reason)); });
    var realError = console.error.bind(console);
    console.error = function () { window.__errors.push(Array.prototype.join.call(arguments, ' ')); realError.apply(null, arguments); };

    window.fetch = function (url, opts) {
        var u = new URL(url, 'http://test.invalid/');
        var action = u.searchParams.get('action');
        var reply = function (text) { return Promise.resolve({ text: function () { return Promise.resolve(text); } }); };
        if (opts && opts.method === 'POST') {
            window.__posts.push({ action: action, body: String(opts.body), csrf: u.searchParams.get('CSRFToken') });
            var answer = window.__replies[action];
            if (answer === 'reject') {
                return Promise.reject(new Error('offline'));
            }
            if (answer === 'hold') {
                return new Promise(function (done) {
                    window.__release = function (later) { done(reply(JSON.stringify(later))); };
                });
            }
            return reply(typeof answer === 'string' ? answer : JSON.stringify(answer || { ok: 'Saved' }));
        }
        window.__gets.push({ action: action, after: window.__posts.length });
        if (action === 'form_preview') {
            return reply('<div class="fb-preview" inert></div>');
        }
        var key = [action, u.searchParams.get('builtin') || '', u.searchParams.get('field') || '', u.searchParams.get('id') || ''].join('|');
        return reply(window.__editors[key] || '<p>missing editor ' + key + '</p>');
    };
}());
