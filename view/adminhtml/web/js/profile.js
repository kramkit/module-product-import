define(['mage/translate'], function ($t) {
    'use strict';

    var fieldCode = /^[a-z][a-z0-9_]{0,63}$/,
        numericOps = ['add', 'multiply', 'markup', 'discount', 'margin', 'currency', 'buffer', 'floor', 'ceiling', 'round'],
        textOps = ['prefix', 'suffix', 'default', 'constant', 'replace'],
        templates = {
            prices: {sku: 'sku', price: 'price'},
            stock: {sku: 'sku', qty: 'qty'},
            update: {sku: 'sku', name: 'name'},
            store: {sku: 'sku', name: 'name'},
            upsert: {sku: 'sku', name: 'name', price: 'price', weight: 'weight'},
            catalog: {},
            supplier: {supplier_sku: 'supplier_sku', cost: 'cost', qty: 'qty', lead_days: 'lead_days', version: 'version'}
        };

    function make(tag, value) {
        var element = document.createElement(tag);

        if (value !== undefined) {
            element.textContent = value;
        }
        return element;
    }

    function format(message, value) {
        return message.replace('%1', value);
    }

    function wizard(form) {
        var steps = Array.from(form.querySelectorAll('[data-kk-step]')),
            panels = Array.from(form.querySelectorAll('[data-kk-panel]')),
            back = form.querySelector('[data-kk-back]'),
            next = form.querySelector('[data-kk-next]'),
            save = form.querySelector('[data-kk-save]'),
            current = 0,
            handlingInvalid = false;

        function show(index) {
            current = index;
            panels.forEach(function (panel, position) {
                panel.hidden = position !== current;
                if (position === current) {
                    steps[position].setAttribute('aria-current', 'step');
                } else {
                    steps[position].removeAttribute('aria-current');
                }
            });
            if (back) {
                back.hidden = current === 0;
                next.hidden = current === panels.length - 1;
                save.hidden = form.dataset.saved !== '1' && current !== panels.length - 1;
            }
        }

        form.querySelector('[data-kk-navigation]').hidden = false;
        steps.forEach(function (step, index) {
            step.addEventListener('click', function () {
                show(index);
            });
        });
        if (back) {
            back.addEventListener('click', function () {
                show(current - 1);
                steps[current].focus();
            });
            next.addEventListener('click', function () {
                var invalid = panels[current].querySelector(':invalid');

                if (invalid) {
                    invalid.reportValidity();
                    return;
                }
                show(current + 1);
                steps[current].focus();
            });
            form.addEventListener('invalid', function (event) {
                var invalidPanel = event.target.closest('[data-kk-panel]');
                if (!invalidPanel || handlingInvalid) {
                    return;
                }
                handlingInvalid = true;
                show(panels.indexOf(invalidPanel));
                window.setTimeout(function () { handlingInvalid = false; }, 0);
            }, true);
        }
        show(0);
    }

    function mapping(form, editable) {
        var mode = form.querySelector('#kk-mode'),
            store = form.querySelector('#kk-store_id'),
            area = form.querySelector('[data-kk-mapping]'),
            template = form.querySelector('[data-kk-field-template]'),
            catalogHelp = form.querySelector('[data-kk-catalog-help]'),
            addField = form.querySelector('[data-kk-add-field]'),
            nextRow = area.children.length;

        function scope() {
            return mode.value === 'update' && store.value !== '0' ? 'store' : mode.value;
        }

        function visibleRows() {
            return Array.from(area.querySelectorAll('[data-kk-for]:not([hidden])'));
        }

        function notify() {
            form.dispatchEvent(new Event('kk:profile-mapping'));
        }

        function current() {
            var result = Object.create(null);
            visibleRows().forEach(function (row) {
                var target = row.querySelector('[data-kk-target]').value.trim(),
                    source = row.querySelector('[data-kk-source]').value;
                if (target && source) {
                    if (!fieldCode.test(target) || Object.prototype.hasOwnProperty.call(result, target)) {
                        throw new Error($t('Use a different valid Magento field code for each mapped target.'));
                    }
                    result[target] = source;
                }
            });
            return result;
        }

        function update() {
            Array.from(area.children).forEach(function (row) {
                var shown = row.dataset.kkFor.split(' ').includes(scope());

                row.hidden = !shown;
                row.querySelectorAll('input').forEach(function (input) {
                    input.disabled = !shown;
                });
            });
            catalogHelp.hidden = scope() !== 'catalog';
            if (editable) {
                addField.hidden = catalogHelp.hidden;
                form.querySelector('#kk-template').value = mode.value;
            }
            notify();
        }

        function add(target, source) {
            var row = template.content.firstElementChild.cloneNode(true),
                targetInput = row.querySelector('[data-kk-target]'),
                sourceInput = row.querySelector('[data-kk-source]'),
                prefix = 'profile[mapping_rows][' + nextRow + ']';

            if (visibleRows().length >= 512) {
                form.querySelector('[data-kk-map-status]').textContent = $t('Map up to 512 fields per profile.');
                return null;
            }
            nextRow += 1;
            targetInput.name = prefix + '[target]';
            targetInput.value = target;
            sourceInput.name = prefix + '[source]';
            sourceInput.value = source;
            area.appendChild(row);
            update();
            return targetInput;
        }

        function fill(suggested) {
            var rows = visibleRows(),
                used = new Set(rows.map(function (row) { return row.querySelector('[data-kk-source]').value; })),
                filled = 0;

            Object.keys(suggested).forEach(function (target) {
                var row = rows.find(function (entry) {
                        return entry.querySelector('[data-kk-target]').value === target;
                    }),
                    source = suggested[target],
                    sourceInput = row && row.querySelector('[data-kk-source]');

                if (used.has(source) || (sourceInput && sourceInput.value)) {
                    return;
                }
                if (sourceInput) {
                    sourceInput.value = source;
                } else if (scope() !== 'catalog' || !add(target, source)) {
                    return;
                }
                used.add(source);
                filled += 1;
            });
            notify();
            form.querySelector('[data-kk-map-status]').textContent = filled ?
                format($t('Filled %1 empty mappings. Review the selected columns.'), filled) :
                $t('No empty mappings match the available suggestions.');
        }

        function assign(target, source) {
            var row = visibleRows().find(function (entry) {
                return entry.querySelector('[data-kk-target]').value === target;
            });
            if (row) {
                row.querySelector('[data-kk-source]').value = source;
                notify();
            } else if (scope() === 'catalog') {
                add(target, source);
            }
        }

        mode.addEventListener('change', function () {
            if (!['update', 'catalog'].includes(mode.value)) {
                store.value = '0';
            }
            update();
        });
        store.addEventListener('change', update);
        area.addEventListener('input', notify);
        if (editable) {
            form.querySelector('[data-kk-mapping-tools]').hidden = false;
            addField.addEventListener('click', function () {
                var input = add('', '');
                if (input) {
                    input.focus();
                }
            });
            area.addEventListener('click', function (event) {
                var button = event.target.closest('[data-kk-remove-field]');
                if (button) {
                    button.closest('[data-kk-for]').remove();
                    update();
                    addField.focus();
                }
            });
            form.querySelector('[data-kk-template]').addEventListener('change', function () {
                form.querySelector('[data-kk-map-status]').textContent = $t('Apply the template to change the mode and fill empty mappings.');
            });
        }
        update();
        return {
            useTemplate: function (choice) {
                mode.value = choice || form.querySelector('#kk-template').value;
                mode.dispatchEvent(new Event('change'));
            },
            hasValues: function () {
                return visibleRows().some(function (row) { return row.querySelector('[data-kk-source]').value !== ''; });
            },
            current: current,
            scope: scope,
            assign: assign,
            fill: fill
        };
    }

    async function sampleRequest(form, data, signal) {
        data.set('form_key', form.querySelector('[name="form_key"]').value);
        var response = await fetch(form.dataset.sampleUrl, {
                method: 'POST',
                credentials: 'same-origin',
                body: data,
                headers: {'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json'},
                signal: signal
            }),
            payload = await response.json();
        if (!response.ok) {
            throw new Error(payload.message || $t('The sample could not be read. Check the file and try again.'));
        }
        return payload;
    }

    function showError(error) {
        return error instanceof SyntaxError ?
            $t('The server did not return a file preview. Check your session and the server upload limit.') : error.message;
    }

    function action(label, handler, css) {
        var button = make('button', label);
        button.className = css || 'action-default';
        button.type = 'button';
        button.addEventListener('click', handler);
        return button;
    }

    function filePreview(form, columns, sampleChanged) {
        var sample = form.querySelector('#kk-sample-file'),
            filename = form.querySelector('#kk-filename'),
            button = form.querySelector('[data-kk-sample]'),
            suggest = form.querySelector('[data-kk-suggest]'),
            status = form.querySelector('[data-kk-sample-status]'),
            results = form.querySelector('[data-kk-sample-results]'),
            datalist = form.querySelector('#kk-sample-columns'),
            columnBrowser = form.querySelector('[data-kk-column-browser]'),
            columnList = form.querySelector('[data-kk-column-list]'),
            conflicts = form.querySelector('[data-kk-map-conflicts]'),
            recommendation = form.querySelector('[data-kk-recommendation]'),
            modeChoice = form.querySelector('[data-kk-recommend-mode]'),
            settings = ['filename', 'delimiter', 'encoding', 'record_path'],
            sampleData = null,
            request = null;

        function reviewAmbiguities() {
            conflicts.replaceChildren();
            conflicts.hidden = true;
            var issues = sampleData && sampleData.ambiguities[columns.scope()], mapped;
            if (!issues) {
                return;
            }
            try {
                mapped = columns.current();
            } catch {
                return;
            }
            Object.keys(issues).forEach(function (target) {
                var candidates = issues[target], row, label;
                if (mapped[target] && sampleData.columns.includes(mapped[target])) {
                    return;
                }
                conflicts.hidden = false;
                row = make('div');
                label = make('strong', format($t('Choose a source for %1'), target));
                row.appendChild(label);
                candidates.forEach(function (column) {
                    row.appendChild(action(column, function () {
                        columns.assign(target, column);
                        var input = Array.from(form.querySelectorAll('[data-kk-for]:not([hidden])'))
                            .find(function (entry) { return entry.querySelector('[data-kk-target]').value === target; });
                        if (input) {
                            input.querySelector('[data-kk-source]').focus();
                        }
                    }));
                });
                conflicts.appendChild(row);
            });
        }

        function showLayout(data) {
            var info = [data.layout.format.toUpperCase()],
                mode = data.recommended_mode,
                options = Array.from(form.querySelector('#kk-mode').options),
                selected = options.find(function (option) { return option.value === mode; });
            if (data.layout.delimiter) {
                info.push(form.querySelector('#kk-delimiter option[value="' + data.layout.delimiter + '"]').textContent);
            }
            if (data.layout.record_path) {
                info.push(format($t('Record path %1'), data.layout.record_path));
                if (data.layout.detected_path) {
                    form.querySelector('#kk-record_path').value = data.layout.record_path;
                }
            }
            form.querySelector('[data-kk-layout]').textContent = info.join(' · ');
            recommendation.hidden = false;
            modeChoice.hidden = !selected || columns.scope() === mode;
            if (selected) {
                modeChoice.textContent = format($t('Use %1'), selected.textContent.trim());
            }
        }

        function populate(data) {
            var table = make('table'),
                header = table.createTHead().insertRow(),
                body = table.createTBody();
            table.className = 'data-grid kk-sample-table';
            table.createCaption().textContent = $t('Sample Rows');
            data.columns.forEach(function (column) {
                var cell = make('th', column),
                    option = make('option'),
                    chip = make('span', column);
                cell.scope = 'col';
                cell.className = 'data-grid-th';
                header.appendChild(cell);
                option.value = column;
                datalist.appendChild(option);
                chip.className = 'kk-source-chip';
                chip.draggable = true;
                chip.addEventListener('dragstart', function (event) {
                    event.dataTransfer.effectAllowed = 'copy';
                    event.dataTransfer.setData('application/x-kk-source', column);
                    event.dataTransfer.setData('text/plain', column);
                });
                columnList.appendChild(chip);
            });
            data.rows.forEach(function (record) {
                var row = body.insertRow();
                data.columns.forEach(function (column) {
                    var value = Object.prototype.hasOwnProperty.call(record, column) ? record[column] : '';
                    row.insertCell().textContent = value;
                });
            });
            if (data.drift && data.drift.length) {
                results.appendChild(make('h3', $t('Mapped columns missing from the sample')));
                results.appendChild(make('p', $t('Choose a replacement, test the mapping and run a new preview before applying changes.')));
                data.drift.forEach(function (item) {
                    var line = make('p', item.field + ' → ' + item.missing + ' ');
                    item.candidates.forEach(function (source) {
                        var replace = make('button', format($t('Try %1'), source));
                        replace.type = 'button';
                        replace.addEventListener('click', function () {
                            columns.assign(item.field, source);
                            reviewAmbiguities();
                            status.textContent = $t('Replacement proposed. Test this row and review the result before saving.');
                        });
                        line.appendChild(replace);
                    });
                    results.appendChild(line);
                });
            }
            if (data.insights && data.insights.length) {
                results.appendChild(make('h3', $t('Suggestions from sample values')));
                results.appendChild(make('p', $t('Check the product identity, category path, currency and unit before mapping. Add transformation rules for symbols or unit conversions.')));
                data.insights.forEach(function (hint) {
                    var row = make('div'), units = hint.units.concat(hint.currencies);
                    row.appendChild(make('strong', hint.source + ' '));
                    if (units.length) {
                        row.appendChild(make('span', units.join(', ') + ' '));
                    }
                    Object.keys(hint.matches).forEach(function (target) {
                        var choose = make('button', format($t('Map to %1'), target) +
                            ' (' + hint.matches[target] + '/' + hint.total + ')');
                        choose.type = 'button';
                        choose.className = 'action-secondary';
                        choose.addEventListener('click', function () {
                            var supported = Array.from(form.querySelectorAll('[data-kk-target]')).some(function (field) {
                                return field.value === target && !field.disabled && !field.closest('[hidden]');
                            });
                            if (!supported && columns.scope() !== 'catalog') {
                                status.textContent = $t('Choose an import mode that supports this field first.');
                                return;
                            }
                            columns.assign(target, hint.source);
                            status.textContent = format($t('Review the new mapping for %1 and test it before saving.'), target);
                            reviewAmbiguities();
                        });
                        row.appendChild(choose);
                    });
                    results.appendChild(row);
                });
            }
            results.appendChild(table);
            results.hidden = false;
            columnBrowser.hidden = false;
            status.textContent = format($t('Showing %1 records. Review the suggested columns in Mapping.'), data.rows.length);
            showLayout(data);
            reviewAmbiguities();
        }

        function clear() {
            if (request) {
                request.abort();
                request = null;
            }
            sampleData = null;
            suggest.disabled = true;
            results.hidden = true;
            recommendation.hidden = true;
            columnBrowser.hidden = true;
            results.replaceChildren();
            datalist.replaceChildren();
            columnList.replaceChildren();
            status.textContent = '';
            button.disabled = false;
            reviewAmbiguities();
            sampleChanged(null);
        }

        form.querySelector('[data-kk-sample-box]').hidden = false;
        sample.addEventListener('change', function () {
            var match = sample.files[0] && /^(.*)\.(csv|tsv|json|xml|xlsx|ods|zip|gz)$/i.exec(sample.files[0].name);
            clear();
            if (match && !filename.value) {
                filename.value = (match[1].replace(/[^a-z0-9_-]+/gi, '-').replace(/^[^a-z0-9]+/i, '').slice(0, 120) ||
                    'supplier') + '.' + match[2].toLowerCase();
            }
        });
        settings.forEach(function (key) {
            var input = form.querySelector('#kk-' + key);
            input.addEventListener(input.tagName === 'SELECT' ? 'change' : 'input', clear);
        });
        form.addEventListener('kk:profile-mapping', reviewAmbiguities);

        var inbox = form.querySelector('[data-kk-inbox-sample]');
        if (inbox) {
            inbox.addEventListener('click', function () { inspect(true); });
        }
        button.addEventListener('click', function () { inspect(false); });

        async function inspect(saved) {
            var data = new FormData(), current, payload;
            if (!saved && !sample.files[0]) {
                status.textContent = $t('Choose a local sample file.');
                sample.focus();
                return;
            }
            if (!filename.reportValidity()) {
                return;
            }
            clear();
            current = new AbortController();
            request = current;
            if (saved) {
                data.set('inbox_id', form.elements.id.value);
                data.set('revision', form.elements.revision.value);
            } else {
                data.set('sample_file', sample.files[0]);
            }
            settings.forEach(function (key) {
                data.set(key, form.querySelector('#kk-' + key).value.trim());
            });
            button.disabled = true;
            status.textContent = $t('Reading the sample file…');
            try {
                payload = await sampleRequest(form, data, current.signal);
                if (request !== current) {
                    return;
                }
                sampleData = payload;
                populate(payload);
                suggest.disabled = false;
                if (form.dataset.saved === '0' && form.dataset.pending === '0' && !columns.hasValues()) {
                    columns.fill(payload.suggestions[columns.scope()] || {});
                }
                sampleChanged(payload);
            } catch (error) {
                if (request === current) {
                    status.textContent = showError(error);
                }
            } finally {
                if (request === current) {
                    request = null;
                    button.disabled = false;
                }
            }
        }

        suggest.addEventListener('click', function () {
            if (sampleData) {
                columns.fill(sampleData.suggestions[columns.scope()] || {});
            }
        });
        form.querySelector('[data-kk-template]').addEventListener('click', function () {
            columns.useTemplate();
            columns.fill(sampleData ? (sampleData.suggestions[columns.scope()] || {}) : templates[columns.scope()]);
        });
        modeChoice.addEventListener('click', function () {
            if (sampleData && sampleData.recommended_mode) {
                columns.useTemplate(sampleData.recommended_mode);
                columns.fill(sampleData.suggestions[columns.scope()] || {});
                modeChoice.hidden = true;
            }
        });
    }

    function control(container, label, input) {
        var wrap = make('label'), title = make('span', label);
        wrap.className = 'kk-field';
        wrap.append(title, input);
        container.appendChild(wrap);
        return input;
    }

    function field(container, label, value, update, options) {
        var input = make('input');
        input.className = 'admin__control-text';
        input.type = 'text';
        Object.entries(options || {}).forEach(function (entry) {
            input.setAttribute(entry[0], entry[1]);
        });
        input.value = value == null ? '' : value;
        input.addEventListener('input', function () { update(input.value); });
        return control(container, label, input);
    }

    function select(container, label, options, selected, update) {
        var input = make('select');
        input.className = 'admin__control-select';
        Object.entries(options).forEach(function (entry) {
            var option = make('option', entry[1]);
            option.value = entry[0];
            input.appendChild(option);
        });
        input.value = selected;
        input.addEventListener('change', function () { update(input.value); });
        return control(container, label, input);
    }

    function sourceFilters(form) {
        var tree = form.querySelector('[data-kk-filter-tree]'),
            json = form.querySelector('[name="profile[filters_json]"]'),
            filters = JSON.parse(json.value || '{}'),
            ops = {
                eq: $t('Equals'), ne: $t('Does not equal'), contains: $t('Contains'),
                prefix: $t('Starts with'), suffix: $t('Ends with'), empty: $t('Is empty'), filled: $t('Is present'),
                gt: $t('Greater than'), ge: $t('At least'), lt: $t('Less than'), le: $t('At most')
            };

        function save() {
            json.value = JSON.stringify(filters.rules.length ? filters : {});
        }

        function refresh() {
            tree.replaceChildren();
            draw(tree, filters, false);
            save();
        }

        function draw(box, group, nested) {
            var tools = make('div');
            tools.className = 'kk-import-inline';
            box.appendChild(tools);
            select(tools, $t('Match'), {all: $t('All conditions (AND)'), any: $t('Any condition (OR)')},
                group.match, function (mode) {
                    group.match = mode;
                    save();
                });
            if (group.rules.length < 12) {
                tools.appendChild(action($t('Add Condition'), function () {
                    group.rules.push({field: '', op: 'eq', value: ''});
                    refresh();
                }));
                if (!nested) {
                    tools.appendChild(action($t('Add Group'), function () {
                        group.rules.push({match: 'any', rules: [{field: '', op: 'eq', value: ''}]});
                        refresh();
                    }));
                }
            }
            group.rules.forEach(function (rule, index) {
                var row = make('div'), value;
                row.className = rule.rules ? 'kk-import-section' : 'kk-field-grid';
                box.appendChild(row);
                if (rule.rules) {
                    draw(row, rule, true);
                } else {
                    field(row, $t('Source Column'), rule.field, function (name) {
                        rule.field = name;
                        save();
                    }, {list: 'kk-sample-columns', maxlength: '256', required: 'required'});
                    select(row, $t('Condition'), ops, rule.op, function (op) {
                        rule.op = op;
                        value.disabled = ['filled', 'empty'].includes(op);
                        save();
                    });
                    value = field(row, $t('Compare With'), rule.value, function (input) {
                        rule.value = input;
                        save();
                    }, {maxlength: '512'});
                    value.disabled = ['filled', 'empty'].includes(rule.op);
                }
                row.appendChild(action(rule.rules ? $t('Remove Group') : $t('Remove Condition'), function () {
                    group.rules.splice(index, 1);
                    refresh();
                }));
            });
        }

        if (!Array.isArray(filters.rules)) {
            filters = {match: 'all', rules: []};
        }
        refresh();
    }

    function ruleEditor(form, columns, showPreview) {
        var builder = form.querySelector('[data-kk-builder]'),
            json = form.querySelector('#kk-transforms'),
            target = builder.querySelector('[data-kk-rule-target]'),
            status = builder.querySelector('[data-kk-rule-status]'),
            list = builder.querySelector('[data-kk-rules]'),
            operations = builder.querySelector('[data-kk-operations]'),
            known = Object.fromEntries(Array.from(operations.content.querySelectorAll('option')).map(function (option) {
                return [option.value, option.textContent];
            })),
            tests = {
                equals: $t('Equals'), not_equals: $t('Does Not Equal'), contains: $t('Contains'),
                starts_with: $t('Starts With'), blank: $t('Is Blank'), not_blank: $t('Is Present'),
                greater_than: $t('Greater Than'), greater_or_equal: $t('At Least'),
                less_than: $t('Less Than'), less_or_equal: $t('At Most')
            },
            arithmetic = {
                add: $t('Add'), subtract: $t('Subtract'), multiply: $t('Multiply'),
                divide: $t('Divide'), min: $t('Use the Smaller Value'), max: $t('Use the Larger Value')
            },
            rules = Object.create(null),
            sourceRows = null;

        function validateSteps(steps, depth) {
            return depth <= 3 && Array.isArray(steps) && steps.length <= 16 && steps.every(function (step) {
                return step && Object.prototype.hasOwnProperty.call(known, step.op) &&
                    (step.op !== 'if' || (step.condition && validateSteps(step.then, depth + 1) &&
                        validateSteps(step.else || [], depth + 1)));
            });
        }

        function read() {
            var parsed = JSON.parse(json.value || '{}');
            if (!parsed || Array.isArray(parsed) || typeof parsed !== 'object' || !Object.keys(parsed).every(function (key) {
                return fieldCode.test(key) && validateSteps(parsed[key], 0);
            })) {
                throw new Error($t('Use a JSON object with target fields and lists of supported rule operations.'));
            }
            return Object.assign(Object.create(null), parsed);
        }

        function sync() {
            var active = Object.create(null);
            Object.getOwnPropertyNames(rules).forEach(function (key) {
                if (rules[key].length) {
                    active[key] = rules[key];
                }
            });
            json.value = JSON.stringify(active, null, 2);
            json.setCustomValidity('');
            showPreview();
        }

        function targets() {
            var current = target.value, mapped, error;
            try {
                mapped = Object.keys(columns.current());
            } catch (exception) {
                mapped = [];
                error = exception.message;
            }
            if (!mapped.length && columns.scope() === 'catalog' && sourceRows) {
                mapped = sourceRows.columns.filter(function (name) { return fieldCode.test(name); });
            }
            target.replaceChildren();
            var configured = Object.getOwnPropertyNames(rules).filter(function (key) { return rules[key].length; });
            Array.from(new Set(mapped.concat(configured))).forEach(function (key) {
                var option = make('option', key);
                option.value = key;
                target.appendChild(option);
            });
            if (Array.from(target.options).some(function (option) { return option.value === current; })) {
                target.value = current;
            }
            target.disabled = !target.options.length;
            status.textContent = error || '';
        }

        function sourceField(container, config, title, optional) {
            return field(container, title, config.source, function (value) {
                if (optional && !value) {
                    delete config.source;
                } else {
                    config.source = value;
                }
                sync();
            }, {list: 'kk-sample-columns', maxlength: '256', placeholder: optional ? $t('Current value') : ''});
        }

        function defaults(op) {
            if (numericOps.includes(op)) {
                return {op: op, value: op === 'currency' ? 1 : 0};
            }
            if (textOps.includes(op)) {
                return Object.assign({op: op, value: ''}, op === 'replace' ? {find: ''} : {});
            }
            switch (op) {
            case 'if': return {op: op, condition: {operator: 'blank'}, then: [], else: []};
            case 'calculate': return {op: op, operator: 'add', source: ''};
            case 'combine': return {op: op, sources: [''], separator: ' ', include_current: true};
            case 'split': return {op: op, separator: '/', index: 0};
            case 'lookup': return {op: op, value: {}, missing: 'error'};
            case 'map': return {op: op, value: {}};
            default: return {op: op};
            }
        }

        function pairs(container, step) {
            var pairsBox = make('div'), items = Object.entries(step.value || {});
            pairsBox.className = 'kk-rule-pairs';

            function update() {
                var values = Object.create(null), valid = true;
                Array.from(pairsBox.children).forEach(function (row, index) {
                    var key = row.querySelector('input'), entry = items[index],
                        duplicate = Object.prototype.hasOwnProperty.call(values, entry[0]);
                    if (duplicate || !entry[0]) {
                        key.setCustomValidity($t('Enter a unique source value.'));
                        valid = false;
                    } else {
                        key.setCustomValidity('');
                        values[entry[0]] = entry[1];
                    }
                });
                if (valid) {
                    step.value = values;
                    sync();
                }
            }

            function renderPairs() {
                pairsBox.replaceChildren();
                items.forEach(function (entry, index) {
                    var row = make('div');
                    row.className = 'kk-pair';
                    field(row, $t('Source Value'), entry[0], function (value) { entry[0] = value; update(); }, {maxlength: '1024'});
                    field(row, $t('Mapped Value'), entry[1], function (value) { entry[1] = value; update(); }, {maxlength: '1024'});
                    row.appendChild(action($t('Remove Pair'), function () {
                        items.splice(index, 1);
                        renderPairs();
                        update();
                    }));
                    pairsBox.appendChild(row);
                });
            }

            container.append(pairsBox, action($t('Add Value Pair'), function () {
                if (items.length < 500) {
                    items.push(['', '']);
                    renderPairs();
                    update();
                    pairsBox.lastElementChild.querySelector('input').focus();
                }
            }));
            renderPairs();
        }

        function ruleFields(container, step) {
            if (numericOps.includes(step.op) || textOps.includes(step.op)) {
                if (step.op === 'replace') {
                    field(container, $t('Text to Find'), step.find, function (value) { step.find = value; sync(); }, {maxlength: '1024'});
                }
                field(container, numericOps.includes(step.op) ? $t('Numeric Value') : $t('Text Value'), step.value, function (value) {
                    step.value = numericOps.includes(step.op) && value.trim() !== '' && Number.isFinite(Number(value)) ?
                        Number(value) : value;
                    sync();
                }, {maxlength: '1024'});
            }
            if (step.op === 'split' || step.op === 'combine') {
                field(container, $t('Separator'), step.separator, function (value) { step.separator = value; sync(); }, {maxlength: '1024'});
            }
            if (step.op === 'split') {
                field(container, $t('Segment Number'), Number(step.index) + 1, function (value) {
                    step.index = value.trim() === '' ? '' : Number(value) - 1;
                    sync();
                }, {type: 'number', min: '1', max: '64', step: '1'});
            }
            if (step.op === 'combine') {
                var include = make('input');
                include.type = 'checkbox';
                include.checked = step.include_current !== false;
                include.addEventListener('change', function () { step.include_current = include.checked; sync(); });
                control(container, $t('Include Current Value First'), include).parentElement.classList.add('kk-rule-checkbox');
                step.sources.forEach(function (source, index) {
                    field(container, format($t('Source Column %1'), index + 1), source, function (value) {
                        step.sources[index] = value;
                        sync();
                    }, {list: 'kk-sample-columns', maxlength: '256'});
                    if (step.sources.length > 1) {
                        container.appendChild(action(format($t('Remove Column %1'), index + 1), function () {
                            step.sources.splice(index, 1);
                            sync();
                            render();
                        }));
                    }
                });
                if (step.sources.length < 8) {
                    container.appendChild(action($t('Add Source Column'), function () {
                        step.sources.push('');
                        sync();
                        render();
                    }));
                }
            }
            if (step.op === 'calculate') {
                select(container, $t('Calculation'), arithmetic, step.operator, function (value) { step.operator = value; sync(); });
                sourceField(container, step, $t('Other Source Column'), false);
            }
            if (step.op === 'lookup') {
                sourceField(container, step, $t('Lookup Source Column'), true);
                select(container, $t('When No Value Matches'), {error: $t('Flag an Error'), keep: $t('Keep the Source Value'),
                    blank: $t('Use a Blank')}, step.missing || 'error', function (value) { step.missing = value; sync(); });
            }
            if (step.op === 'map' || step.op === 'lookup') {
                pairs(container, step);
            }
        }

        function total(steps) {
            return steps.reduce(function (count, step) {
                return count + 1 + (step.op === 'if' ? total(step.then) + total(step.else || []) : 0);
            }, 0);
        }

        function branch(container, step, key, label, depth, root) {
            var box = make('fieldset'), legend = make('legend', label);
            box.className = 'kk-rule-branch';
            step[key] = step[key] || [];
            box.appendChild(legend);
            renderSteps(box, step[key], depth + 1, root);
            container.appendChild(box);
        }

        function renderSteps(container, steps, depth, root) {
            steps.forEach(function (step, index) {
                var box = make('div'), heading = make('div'), details = make('div'),
                    operation = operations.content.firstElementChild.cloneNode(true),
                    controls = make('div');
                box.className = 'kk-rule-card';
                heading.className = 'kk-rule-heading';
                controls.className = 'kk-rule-actions';
                details.className = 'kk-rule-fields';
                operation.value = step.op;
                operation.querySelector('option[value="if"]').disabled = depth >= 3;
                operation.addEventListener('change', function () {
                    var chosen = operation.value;
                    steps[index] = defaults(chosen);
                    sync();
                    render();
                });
                control(heading, $t('Operation'), operation);
                [[-1, $t('Move Up')], [1, $t('Move Down')], [0, $t('Remove')]].forEach(function (entry) {
                    var direction = entry[0], button = action(entry[1], function () {
                        var removed = steps.splice(index, 1)[0];
                        if (direction) {
                            steps.splice(index + direction, 0, removed);
                        }
                        sync();
                        render();
                    });
                    button.disabled = !!direction && !steps[index + direction];
                    controls.appendChild(button);
                });
                heading.appendChild(controls);
                box.append(heading, details);
                if (step.op === 'if') {
                    sourceField(details, step.condition, $t('Condition Source Column'), true);
                    select(details, $t('Condition'), tests, step.condition.operator, function (value) {
                        step.condition.operator = value;
                        sync();
                        render();
                    });
                    if (!['blank', 'not_blank'].includes(step.condition.operator)) {
                        field(details, $t('Compare With'), step.condition.value, function (value) {
                            step.condition.value = value;
                            sync();
                        }, {maxlength: '1024'});
                    }
                    branch(box, step, 'then', $t('Then'), depth, root);
                    branch(box, step, 'else', $t('Else'), depth, root);
                } else {
                    ruleFields(details, step);
                }
                container.appendChild(box);
            });
            var add = action(depth ? $t('Add Branch Step') : $t('Add Transformation'), function () {
                if (total(root) < 16) {
                    steps.push(defaults('trim'));
                    sync();
                    render();
                }
            }, 'action-secondary');
            add.disabled = total(root) >= 16;
            container.appendChild(add);
        }

        function render() {
            list.replaceChildren();
            if (!target.value) {
                list.appendChild(make('p', $t('Map a source column to add transformation steps.')));
                return;
            }
            var key = target.value,
                selected = rules[key] || [],
                editable = make('div');
            editable.className = 'kk-rule-stack';
            if (!rules[key]) {
                Object.defineProperty(rules, key, {value: selected, configurable: true, enumerable: false});
            }
            renderSteps(editable, selected, 0, selected);
            list.appendChild(editable);
        }

        function fromJson() {
            try {
                rules = read();
                json.setCustomValidity('');
                status.textContent = '';
                targets();
                render();
            } catch (error) {
                list.replaceChildren();
                status.textContent = error instanceof SyntaxError ? $t('Correct the transformation JSON to use the builder.') : error.message;
                json.setCustomValidity(status.textContent);
                json.closest('details').open = true;
            }
            showPreview();
        }

        builder.hidden = false;
        json.addEventListener('input', fromJson);
        target.addEventListener('change', function () { render(); showPreview(); });
        form.addEventListener('kk:profile-mapping', function () { targets(); render(); showPreview(); });
        fromJson();
        return {
            target: function () { return target.value; },
            operation: function (code) { return known[code] || code; },
            read: read,
            setSample: function (data) { sourceRows = data; targets(); render(); }
        };
    }

    function rulePreview(form, columns) {
        var status = form.querySelector('[data-kk-preview-status]'),
            results = form.querySelector('[data-kk-preview-result]'),
            wrapper = form.querySelector('[data-kk-row-select]'),
            chooser = form.querySelector('[data-kk-preview-row]'),
            editor, data, timer, request;

        function render(payload) {
            var selected = editor.target(), shown = payload.fields.find(function (field) { return field.target === selected; }),
                feedback = make('ul'), proposed = make('dl');
            feedback.className = 'kk-rule-errors';
            payload.errors.forEach(function (error) { feedback.appendChild(make('li', error)); });
            if (feedback.children.length) {
                results.appendChild(feedback);
            }
            if (shown) {
                var incoming = make('p', format($t('Source column %1'), shown.source)), stack = make('ol');
                incoming.className = 'kk-hint';
                stack.className = 'kk-trace';
                results.append(incoming, make('pre', shown.input || $t('Blank')));
                shown.steps.forEach(function (step) {
                    var row = make('li'), label = editor.operation(step.operation), detail = step.error;
                    if (step.selected) {
                        label += step.selected === 'then' ? ' · ' + $t('Then') : ' · ' + $t('Else');
                    }
                    row.append(make('strong', label), make('div', $t('Input')), make('pre', step.input || $t('Blank')));
                    if (detail) {
                        row.appendChild(make('p', detail));
                    } else {
                        row.append(make('div', $t('Output')),
                            make('pre', step.skipped ? $t('Skipped for a blank value') : step.output || $t('Blank')));
                    }
                    if (step.branch) {
                        row.dataset.branch = step.branch;
                    }
                    stack.appendChild(row);
                });
                if (stack.children.length) {
                    results.appendChild(stack);
                }
            }
            proposed.className = 'kk-proposed';
            Object.entries(payload.proposed).forEach(function (entry) {
                if (!selected || selected === entry[0]) {
                    proposed.append(make('dt', entry[0]), make('dd', entry[1]));
                }
            });
            results.append(make('h4', $t('Proposed Value')), proposed);
            if (!proposed.children.length) {
                results.appendChild(make('p', $t('This field has no proposed update.')));
            }
        }

        async function evaluate() {
            var current = new AbortController(), body = new FormData(), payload;
            request = current;
            status.textContent = $t('Checking sample row…');
            try {
                body.set('evaluation', JSON.stringify({
                    mode: columns.scope(),
                    record: data.source_rows[Number(chooser.value)],
                    mapping: columns.current(),
                    transforms: editor.read(),
                    stock_operation: form.querySelector('#kk-stock_operation').value,
                    identifier: form.querySelector('#kk-identifier').value,
                    default_source: form.querySelector('#kk-default_source').value,
                    allow_zero_price: form.querySelector('#kk-allow_zero_price').checked,
                    html: form.querySelector('#kk-html').checked
                }));
                payload = await sampleRequest(form, body, current.signal);
                if (request === current) {
                    results.replaceChildren();
                    render(payload);
                    status.textContent = payload.errors.length ? $t('Review the sample row errors.') : $t('Sample row values checked.');
                }
            } catch (error) {
                if (request === current) {
                    results.replaceChildren();
                    status.textContent = showError(error);
                }
            } finally {
                if (request === current) {
                    request = null;
                }
            }
        }

        function refresh() {
            window.clearTimeout(timer);
            if (request) {
                request.abort();
                request = null;
            }
            results.replaceChildren();
            if (!data) {
                status.textContent = $t('Load a local sample in the Source step.');
                return;
            }
            status.textContent = $t('Checking sample row…');
            timer = window.setTimeout(evaluate, 300);
        }

        ['#kk-identifier', '#kk-stock_operation', '#kk-default_source', '#kk-allow_zero_price', '#kk-html'].forEach(function (selector) {
            form.querySelector(selector).addEventListener('input', refresh);
        });
        chooser.addEventListener('change', refresh);
        return {
            refresh: refresh,
            setEditor: function (value) { editor = value; },
            setSample: function (value) {
                data = value;
                chooser.replaceChildren();
                wrapper.hidden = !value;
                if (value) {
                    value.source_rows.forEach(function (row, index) {
                        var option = make('option', format($t('Record %1'), index + 1));
                        option.value = index;
                        chooser.appendChild(option);
                    });
                }
                editor.setSample(value);
                refresh();
            }
        };
    }

    return function (config, form) {
        var editable = form.dataset.editable === '1',
            columns = mapping(form, editable);
        wizard(form);
        if (editable) {
            var preview = rulePreview(form, columns),
                editor = ruleEditor(form, columns, preview.refresh);
            sourceFilters(form);
            // Submit one bounded value even on hosts with a low max_input_vars setting.
            form.addEventListener('formdata', function (event) {
                var rows = [];
                form.querySelectorAll('[data-kk-mapping] [data-kk-for]:not([hidden])').forEach(function (row) {
                    var target = row.querySelector('[data-kk-target]'), source = row.querySelector('[data-kk-source]');
                    rows.push({target: target.value, source: source.value});
                    event.formData.delete(target.name);
                    event.formData.delete(source.name);
                });
                event.formData.set('profile[mapping_json]', JSON.stringify(rows));
            });
            preview.setEditor(editor);
            filePreview(form, columns, preview.setSample);
        }
    };
});
