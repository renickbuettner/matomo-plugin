/* Fetches the page numbers step by step, so there is something to show and something to stop. */
(function () {
    'use strict';

    // The backend may load the script again without a new page
    if (window.matomoFetch) {
        return;
    }
    window.matomoFetch = true;

    var running = null;

    // The request of October updates the page and shows flash messages on its own, the promise adds the answer
    function ask(button, handler, data) {
        return new Promise(function (resolve, reject) {
            window.jQuery(button).request(handler, {
                data: data,
                success: function (answer) {
                    this.success.apply(this, arguments);
                    resolve(answer);
                },
                error: function () {
                    this.error.apply(this, arguments);
                    reject();
                }
            });
        });
    }

    function show(run, step) {
        var state = run.dialog.querySelector('.matomo-fetch-state');
        var bar = run.dialog.querySelector('progress');

        bar.max = step.total;
        bar.value = step.done;
        state.textContent = state.dataset.progress.replace(':current', step.done + 1).replace(':total', step.total) + ': ' + step.label;
    }

    function close(run) {
        running = null;
        run.button.disabled = false;
        if (run.dialog.open) {
            run.dialog.close();
        }
    }

    async function start(button) {
        var dialog = button.parentNode.querySelector('dialog.matomo-fetch');
        var run = running = { button: button, dialog: dialog, stopped: false };

        button.disabled = true;
        dialog.querySelector('progress').removeAttribute('value');
        dialog.querySelector('.matomo-fetch-state').textContent = '';
        dialog.querySelector('[data-matomo-fetch-cancel]').disabled = false;
        dialog.showModal();
        var id = null;

        try {
            var step = (await ask(button, button.dataset.start, {})).matomoFetch;
            id = step.id;

            // A page that is gone stops asking, the server gives up the run on its own
            while (step.next && !run.stopped && button.isConnected) {
                show(run, step);
                step = (await ask(button, button.dataset.step, { run: id })).matomoFetch;
            }
            // A request that was under way when somebody cancelled has finished by now
            if (run.stopped && step.next) {
                await ask(button, button.dataset.cancel, { run: id });
            }
        } catch (error) {
            // October has shown the message. The run must not stay locked
            if (id) {
                await ask(button, button.dataset.cancel, { run: id }).catch(function () {});
            }
        }

        close(run);
    }

    function cancel() {
        if (!running || running.stopped) {
            return;
        }
        var state = running.dialog.querySelector('.matomo-fetch-state');

        running.stopped = true;
        state.textContent = state.dataset.cancelling;
        running.dialog.querySelector('[data-matomo-fetch-cancel]').disabled = true;
    }

    document.addEventListener('click', function (event) {
        var button = event.target.closest('[data-matomo-fetch]');
        if (button && !running) {
            start(button);
        }
        if (event.target.closest('[data-matomo-fetch-cancel]')) {
            cancel();
        }
    });

    // Escape cancels, and the dialog stays until the request under way has returned
    document.addEventListener('cancel', function (event) {
        if (running && event.target === running.dialog) {
            event.preventDefault();
            cancel();
        }
    }, true);
})();
