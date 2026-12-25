define([], function () {
    'use strict';

    return function (config, form) {
        var type = form.querySelector('[data-kk-connection-type]'),
            auth = form.querySelector('[data-kk-connection-auth]'),
            credentials = form.querySelector('[data-kk-credentials]');

        function showRows(selector, dataKey, names) {
            form.querySelectorAll(selector).forEach(function (row) {
                var show = names.includes(row.dataset[dataKey]);

                row.hidden = !show;
                row.querySelectorAll('input, textarea').forEach(function (input) {
                    input.disabled = !show;
                });
            });
        }

        function refresh() {
            var selected = config.types[type.value],
                methods = Object.keys(selected.auth),
                fields = selected.fields.slice();

            Array.from(auth.options).forEach(function (option) {
                var available = methods.includes(option.value);

                option.hidden = !available;
                option.disabled = !available;
            });
            if (!methods.includes(auth.value)) {
                auth.value = methods[0];
            }
            if (type.value === 'https' && auth.value === 'basic') {
                fields.push('username');
            }
            showRows('[data-kk-destination]', 'kkDestination', fields);
            showRows('[data-kk-secret]', 'kkSecret', selected.auth[auth.value]);
            credentials.hidden = selected.auth[auth.value].length === 0;
        }

        type.addEventListener('change', refresh);
        auth.addEventListener('change', refresh);
        refresh();
    };
});
