define(['mage/translate'], function ($t) {
    'use strict';

    var text = {
        noResults: $t('No matching records.'),
        download: $t('Download Result JSON'),
        request: $t('Working…'),
        correctionProgress: $t('Prepared %1 correction records…'),
        failure: $t('The operation could not be completed. Refresh the page and try again.'),
        available: $t('The download is ready.'),
        more: $t('The table shows the first 100 records. Download the JSON for the full result.'),
        open: $t('Open Saved Profile'),
        revisions: $t('View Current Revisions'),
        report: $t('Open Import Report'),
        sample: $t('Download Sample CSV'),
        use: $t('Load Template into Profile JSON'),
        source: $t('Sample Source Row'),
        details: $t('View Profile Settings'),
        compatible: $t('Compatible with Product Import'),
        incompatible: $t('Changes Required'),
        issues: $t('Incompatible Settings'),
        disconnected: $t('Disconnected Settings'),
        scope: $t('Scope to Review'),
        profit: $t('Estimated Profit by Supplier and Currency'),
        stockout: $t('Stockout Projection'),
        confirm: $t('Confirm the operation before continuing.'),
        yes: $t('Yes'),
        no: $t('No')
    };

    function element(tag, value, className) {
        var result = document.createElement(tag);

        if (value !== undefined) {
            result.textContent = value;
        }
        if (className) {
            result.className = className;
        }

        return result;
    }

    function valueText(value) {
        if (value === null || value === undefined || value === '') {
            return '—';
        }
        if (typeof value === 'boolean') {
            return value ? text.yes : text.no;
        }

        return typeof value === 'object' ? JSON.stringify(value, null, 2) : String(value);
    }

    function readableKey(key) {
        var label = key.replace(/_/g, ' ');

        return label.charAt(0).toUpperCase() + label.slice(1);
    }

    function appendTable(target, rows, title) {
        var wrapper, table, header, heading, body, keys;

        if (!rows.length) {
            if (title) {
                target.appendChild(element('h4', title));
            }
            target.appendChild(element('p', text.noResults));
            return;
        }
        rows = rows.slice(0, 100);
        keys = Array.from(new Set(rows.flatMap(Object.keys)));
        wrapper = element('div', undefined, 'kk-import-table');
        table = element('table', undefined, 'data-grid');
        if (title) {
            table.appendChild(element('caption', title));
        }
        header = table.createTHead().insertRow();
        keys.forEach(function (key) {
            heading = element('th', readableKey(key), 'data-grid-th');
            heading.scope = 'col';
            header.appendChild(heading);
        });
        body = table.createTBody();
        rows.forEach(function (row) {
            var line = body.insertRow();

            keys.forEach(function (key) {
                var cell = line.insertCell(),
                    value = row[key];

                if (value !== null && typeof value === 'object') {
                    cell.appendChild(element('pre', valueText(value)));
                } else {
                    cell.textContent = valueText(value);
                }
            });
        });
        wrapper.appendChild(table);
        target.appendChild(wrapper);
    }

    function appendFields(target, data) {
        var list = element('dl', undefined, 'kk-import-meta');

        Object.keys(data).forEach(function (key) {
            var pair = element('div'),
                value = data[key];

            pair.appendChild(element('dt', readableKey(key)));
            pair.appendChild(element('dd', valueText(value)));
            list.appendChild(pair);
        });
        target.appendChild(list);
    }

    function plainDownload(content, filename, type) {
        var file = content instanceof Blob ? content : new Blob([content], {type: type}),
            url = URL.createObjectURL(file),
            link = element('a');

        link.href = url;
        link.download = filename;
        document.body.appendChild(link);
        link.click();
        link.remove();
        window.setTimeout(function () {
            URL.revokeObjectURL(url);
        }, 1000);
    }

    function downloadButton(target, label, download) {
        var button = element('button', label, 'action-default');

        button.type = 'button';
        button.addEventListener('click', download);
        target.appendChild(button);
    }

    function appendList(target, title, rows) {
        var list;

        if (!rows.length) {
            return;
        }
        target.appendChild(element('h4', title));
        list = element('ul');
        rows.forEach(function (row) {
            list.appendChild(element('li', row));
        });
        target.appendChild(list);
    }

    function appendLink(target, title, url) {
        var link = element('a', title, 'action-default');

        link.href = url;
        target.appendChild(link);
    }

    function appendJson(target, title, data) {
        var details = element('details');

        details.appendChild(element('summary', title));
        details.appendChild(element('pre', valueText(data)));
        target.appendChild(details);
    }

    function sampleCsv(example, delimiter) {
        var quote = function (value) {
            return '"' + String(value).replace(/"/g, '""') + '"';
        };
        var keys = Object.keys(example);

        return keys.map(quote).join(delimiter) + '\r\n' +
            keys.map(function (key) {
                return quote(example[key]);
            }).join(delimiter) + '\r\n';
    }

    function renderTemplate(target, data, desk) {
        var migration = desk.querySelector('[data-kk-migration] [name="profile_json"]'),
            delimiters = {comma: ',', semicolon: ';', pipe: '|', tab: '\t'};

        target.appendChild(element('h4', data.profile.name));
        appendTable(target, [data.example], text.source);
        appendJson(target, text.details, data.profile);
        downloadButton(target, text.sample, function () {
            plainDownload(sampleCsv(data.example, delimiters[data.profile.delimiter] || (/\.tsv$/i.test(data.profile.filename) ? '\t' : ',')),
                data.profile.filename.replace(/\.(?!csv$|tsv$)[^.]+$/i, '-sample.csv'),
                'text/csv;charset=utf-8');
        });
        downloadButton(target, text.use, function () {
            migration.value = JSON.stringify(data.profile, null, 2);
            migration.dispatchEvent(new Event('input', {bubbles: true}));
            migration.focus();
        });
    }

    function showResult(target, payload, desk, formData) {
        var data = payload.data,
            action = payload.operation,
            filename = 'import-' + action + '.json',
            download;

        if (action === 'sample-file') {
            appendTable(target, data.rows, text.source);
            appendList(target, $t('Before importing'), data.notes);
            downloadButton(target, text.sample, function () {
                var lines = [data.columns].concat(data.rows.map(function (row) {
                    return data.columns.map(function (name) { return row[name] || ''; });
                }));
                plainDownload(lines.map(function (cells) {
                    return cells.map(function (cell) {
                        var value = String(cell);
                        if (/^\s*[=+@-]/.test(value) && !/^[+-]\d+(\.\d+)?$/.test(value)) {
                            value = "'" + value;
                        }
                        return '"' + value.replace(/"/g, '""') + '"';
                    }).join(',');
                }).join('\r\n') + '\r\n', 'profile-' + formData.get('id') + '-sample.csv', 'text/csv;charset=utf-8');
            });
            return;
        }
        if (action === 'template') {
            renderTemplate(target, data, desk);
            return;
        }
        if (action === 'inspect') {
            target.appendChild(element('h4', data.compatible ? text.compatible : text.incompatible,
                data.compatible ? 'kk-desk-success' : 'kk-desk-error'));
            appendList(target, text.issues, data.issues);
            appendList(target, text.disconnected, data.disconnected);
            if (data.scope && Object.keys(data.scope).length) {
                target.appendChild(element('h4', text.scope));
                appendFields(target, data.scope);
            }
            if (data.profile && Object.keys(data.profile).length) {
                appendJson(target, text.details, data.profile);
            }
            return;
        }
        download = function () {
            plainDownload(JSON.stringify(data, null, 2) + '\n', filename, 'application/json;charset=utf-8');
        };
        if (action === 'export') {
            filename = 'import-profile-' + formData.get('id') + '.json';
            download();
            target.appendChild(element('p', text.available));
        } else if (payload.profile_url) {
            appendFields(target, {id: data.id, name: data.name, revision: data.revision});
            appendLink(target, text.open, payload.profile_url);
            appendLink(target, text.revisions, payload.versions_url);
        } else if (payload.report_url) {
            appendLink(target, text.report, payload.report_url);
        } else if (action === 'profit') {
            appendTable(target, data.supplier_profit, text.profit);
            appendTable(target, data.stockout_projection, text.stockout);
            if (data.supplier_profit.length > 100 || data.stockout_projection.length > 100) {
                target.appendChild(element('p', text.more));
            }
        } else if (Array.isArray(data)) {
            appendTable(target, data);
            if (data.length > 100) {
                target.appendChild(element('p', text.more));
            }
        } else {
            appendFields(target, data);
        }
        if (!payload.profile_url && !payload.report_url) {
            downloadButton(target, text.download, download);
        }
    }

    async function requestOperation(form, request) {
        var response = await window.fetch(form.action, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
                body: request
            }),
            payload;

        try {
            payload = await response.json();
        } catch (error) {
            throw new Error(text.failure);
        }
        if (!response.ok) {
            throw new Error(payload.message || text.failure);
        }

        return payload;
    }

    async function correctionFile(form, request, target) {
        var page = 1,
            parts = ['[\n'],
            count = 0,
            result, records;

        do {
            request.set('page', String(page));
            result = (await requestOperation(form, request)).data;
            records = result.records;
            if (records.length) {
                if (count) {
                    parts.push(',\n');
                }
                parts.push(records.map(function (record) {
                    return JSON.stringify(record);
                }).join(',\n'));
                count += records.length;
            }
            target.replaceChildren(element('p', text.correctionProgress.replace('%1', String(count))));
            if (result.next_page !== null && result.next_page !== page + 1) {
                throw new Error(text.failure);
            }
            page = result.next_page;
        } while (page !== null);
        parts.push('\n]\n');

        return new Blob(parts, {type: 'application/json;charset=utf-8'});
    }

    return function (config, desk) {
        var migration = desk.querySelector('[data-kk-migration]'),
            migrationPanel = migration && migration.querySelector('[data-kk-import]'),
            reviewedDraft = null;

        var search = desk.querySelector('[data-kk-template-search]');
        if (search) {
            var templates = search.closest('form').elements.template, all = Array.from(templates.options);
            search.hidden = false;
            search.querySelector('input').addEventListener('input', function (event) {
                var terms = event.target.value.toLowerCase().trim().split(/\s+/),
                    choices = all.filter(function (option) {
                        var description = (option.text + ' ' + option.value).toLowerCase();
                        return terms.every(function (term) { return description.includes(term); });
                    });
                templates.replaceChildren(...choices);
                search.querySelector('[aria-live]').textContent = $t('%1 matches').replace('%1', choices.length);
            });
        }
        if (migrationPanel) {
            migration.elements.profile_json.addEventListener('input', function () {
                reviewedDraft = null;
                migrationPanel.hidden = true;
                migration.elements.confirm.checked = false;
                migration.closest('.kk-desk-card').querySelector('[data-kk-result]').hidden = true;
            });
        }
        desk.addEventListener('click', function (event) {
            var suggestion = event.target.closest('[data-kk-suggestion]'), field;
            if (suggestion) {
                field = suggestion.previousElementSibling.querySelector('[data-kk-column]');
                field.value = suggestion.dataset.kkSuggestion;
                suggestion.form.elements.confirm.checked = false;
                field.focus();
            }
        });
        desk.addEventListener('submit', async function (event) {
            var form = event.target,
                buttons, action, request, target, input, payload, file, download;

            if (!form.matches('[data-kk-operation]')) {
                return;
            }
            event.preventDefault();
            action = event.submitter && event.submitter.getAttribute('data-kk-action') || form.elements.operation.value;
            request = new FormData(form);
            if (form.hasAttribute('data-kk-correction')) {
                var corrected = Object.create(null);
                form.querySelectorAll('[data-kk-column]').forEach(function (input) {
                    if (input.value !== input.defaultValue) {
                        corrected[input.dataset.kkColumn] = input.value;
                    }
                });
                corrected._row = form.dataset.kkCorrection;
                request.set('correction', JSON.stringify(corrected));
            }
            request.set('operation', action);
            target = form.closest('.kk-desk-card').querySelector('[data-kk-result]');
            target.hidden = false;
            if (action === 'migrate' &&
                (request.get('profile_json') !== reviewedDraft || request.get('confirm') !== '1')) {
                target.replaceChildren(element('p', text.confirm, 'kk-desk-error'));
                target.focus();
                return;
            }
            buttons = Array.from(form.querySelectorAll('button[type=submit]'));
            buttons.forEach(function (button) {
                button.disabled = true;
            });
            target.setAttribute('aria-busy', 'true');
            target.replaceChildren(element('p', text.request));
            input = request.get('profile_json');
            try {
                if (action === 'correction') {
                    file = await correctionFile(form, request, target);
                    download = function () {
                        plainDownload(file, 'supplier-correction-' + request.get('next-version') + '.json');
                    };
                    target.replaceChildren(element('p', text.available));
                    download();
                    downloadButton(target, text.download, download);
                } else {
                    payload = await requestOperation(form, request);
                    target.replaceChildren();
                    showResult(target, payload, desk, request);
                }
                if (action === 'inspect' && migrationPanel) {
                    reviewedDraft = payload.data.compatible && input === form.elements.profile_json.value ? input : null;
                    migrationPanel.hidden = reviewedDraft === null;
                }
                if (action === 'migrate' && migrationPanel) {
                    reviewedDraft = null;
                    migrationPanel.hidden = true;
                }
                if (form.elements.confirm) {
                    form.elements.confirm.checked = false;
                }
            } catch (error) {
                target.replaceChildren(element('p', error.message || text.failure, 'kk-desk-error'));
            } finally {
                target.removeAttribute('aria-busy');
                target.focus();
                buttons.forEach(function (button) {
                    button.disabled = false;
                });
            }
        });
    };
});
