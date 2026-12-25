define(['mage/translate'], function ($t) {
    'use strict';

    var pageSize = 25;

    function element(tag, text, className) {
        var node = document.createElement(tag);

        if (text !== undefined) {
            node.textContent = text;
        }
        if (className) {
            node.className = className;
        }
        return node;
    }

    function action(label, handler) {
        var button = element('button', label, 'action-default');

        button.type = 'button';
        button.addEventListener('click', handler);
        return button;
    }

    function object(value) {
        return value !== null && typeof value === 'object' && !Array.isArray(value);
    }

    function rows(value) {
        return Array.isArray(value) && value.every(object);
    }

    function definition(text) {
        var policy = JSON.parse(text);

        if (!object(policy) || !rows(policy.suppliers) ||
            (policy.source_routes !== undefined && !rows(policy.source_routes)) ||
            !policy.suppliers.every(function (supplier) { return rows(supplier.crosswalk); })) {
            throw new Error($t('Use a policy object with supplier, crosswalk, and optional source-route lists.'));
        }
        return policy;
    }

    function field(record, spec, readonly, onChange) {
        var name = spec[0],
            fallback = spec[2],
            choices = spec[3],
            current = record[name] === undefined || record[name] === null ? fallback : record[name],
            label = element('label', undefined, 'kk-field'),
            control;

        label.append(element('span', spec[1]));
        if (choices) {
            control = element('select', undefined, 'admin__control-select');
            Object.keys(choices).forEach(function (key) {
                var choice = element('option', choices[key]);

                choice.value = key;
                control.append(choice);
            });
            control.value = current;
        } else {
            control = element('input', undefined, 'admin__control-text');
            if (typeof fallback === 'boolean') {
                control.type = 'checkbox';
                control.className = '';
                label.className = 'kk-import-checkbox';
                label.prepend(control);
                control.checked = current === true;
            } else {
                control.type = 'text';
                control.value = Array.isArray(current) ? current.join(', ') : current;
                if (typeof fallback === 'number') {
                    control.inputMode = 'numeric';
                }
            }
        }
        control.disabled = readonly;
        control.addEventListener(choices || typeof fallback === 'boolean' ? 'change' : 'input', function () {
            var value = control.value;

            if (typeof fallback === 'boolean') {
                value = control.checked;
            } else if (Array.isArray(fallback)) {
                value = value.split(',').map(function (item) { return item.trim(); }).filter(Boolean);
            } else if (spec[4] && value === '') {
                value = null;
            }
            record[name] = value;
            if (onChange) {
                onChange(value);
            }
        });
        if (control.type !== 'checkbox') {
            label.append(control);
        }
        return label;
    }

    function fieldset(title, fields, model, readonly, onCodeChange) {
        var panel = element('fieldset'),
            grid = element('div', undefined, 'kk-field-grid');

        panel.append(element('legend', title), grid);
        fields.forEach(function (spec) {
            grid.append(field(model, spec, readonly, spec[0] === 'code' ? onCodeChange : null));
        });
        return panel;
    }

    function pagedRows(title, note, records, fields, newRecord, readonly) {
        var panel = element('fieldset'),
            display = element('div', undefined, 'kk-policy-rows'),
            actions = element('div', undefined, 'kk-import-inline'),
            status = element('span', undefined, 'kk-hint'),
            page = 0,
            previous,
            next;

        function render() {
            var from = page * pageSize,
                to = Math.min(records.length, from + pageSize);

            display.replaceChildren();
            records.slice(from, to).forEach(function (record, index) {
                var line = element('div', undefined, 'kk-policy-row');

                fields.forEach(function (spec) {
                    line.append(field(record, spec, readonly));
                });
                if (!readonly) {
                    line.append(action($t('Remove Row'), function () {
                        records.splice(from + index, 1);
                        if (from >= records.length && page > 0) {
                            page -= 1;
                        }
                        render();
                        display.querySelector('input, select, button')?.focus();
                    }));
                }
                display.append(line);
            });
            previous.disabled = page === 0;
            next.disabled = to >= records.length;
            status.textContent = records.length
                ? $t('%1–%2 of %3').replace('%1', from + 1).replace('%2', to).replace('%3', records.length)
                : $t('No rows');
        }

        panel.append(element('legend', title), element('p', note, 'kk-hint'), display, actions);
        status.setAttribute('aria-live', 'polite');
        previous = action($t('Previous Rows'), function () {
            page -= 1;
            render();
        });
        next = action($t('Next Rows'), function () {
            page += 1;
            render();
        });
        actions.append(previous, next, status);
        if (!readonly) {
            actions.append(action($t('Add Row'), function () {
                records.push(newRecord());
                page = Math.floor((records.length - 1) / pageSize);
                render();
                display.lastElementChild.querySelector('input, select').focus();
            }));
        }
        render();
        return panel;
    }

    function policyFields(policy, readonly) {
        return [
            fieldset($t('Website and Selection'), [
                ['name', $t('Policy Name'), ''],
                ['website_id', $t('Website ID'), 1],
                ['source_code', $t('Default Inventory Source Code'), ''],
                ['strategy', $t('Supplier Selection'), 'lowest_cost', {
                    lowest_cost: $t('Lowest Cost'), priority: $t('Priority'),
                    fastest: $t('Fastest Delivery'), best_value: $t('Best Value')
                }],
                ['quantity_mode', $t('Quantity Calculation'), 'winner_pool', {
                    winner_pool: $t('Selected Physical Pool'), sum_distinct_pools: $t('Sum Distinct Physical Pools')
                }],
                ['region', $t('Destination Country Code'), ''],
                ['auto_reevaluate', $t('Review Availability Automatically'), true]
            ], policy, readonly),
            fieldset($t('Price and Planning'), [
                ['markup_percent', $t('Markup Percent'), '0'],
                ['minimum_margin_percent', $t('Minimum Margin Percent'), '0'],
                ['rounding_increment', $t('Price Rounding Increment'), '0.01'],
                ['safety_stock_days', $t('Safety Stock Days'), 0],
                ['demand_lookback_days', $t('Demand Lookback Days'), 30],
                ['cost_lookback_days', $t('Cost Lookback Days'), 30],
                ['history_weight_percent', $t('Historical Cost Weight Percent'), '0'],
                ['minimum_reliability_percent', $t('Minimum Supplier Reliability Percent'), '0']
            ], policy, readonly),
            pagedRows(
                $t('Inventory Source Routes'),
                $t('Assign an enabled source linked to this website to a specific Magento SKU. An accepted SKU keeps its assigned source.'),
                policy.source_routes || (policy.source_routes = []),
                [['sku', $t('Magento SKU'), ''], ['source_code', $t('Inventory Source Code'), '']],
                function () { return {sku: '', source_code: ''}; },
                readonly
            )
        ];
    }

    function supplierPanel(supplier, readonly, retire) {
        var details = element('details'),
            summary = element('summary', supplier.code || $t('New Supplier')),
            shipping = [
                ['code', $t('Supplier Code'), ''],
                ['enabled', $t('Supplier Enabled'), true],
                ['priority', $t('Priority'), 100],
                ['pool', $t('Physical Pool Code'), '', null, true],
                ['buffer', $t('Stock Buffer'), '0'],
                ['max_age_minutes', $t('Maximum Feed Age in Minutes'), 1440],
                ['max_lead_days', $t('Maximum Lead Days'), 365],
                ['version_clock', $t('Version Clock'), 'sequence', {
                    sequence: $t('Sequence'), unix_seconds: $t('Unix Seconds')
                }],
                ['snapshot_mode', $t('Delivery Mode'), 'full', {
                    full: $t('Full Snapshot'),
                    incremental: $t('Incremental Updates')
                }],
                ['outage_until', $t('Outage End in UTC'), ''],
                ['regions', $t('Destination Country Codes, Comma Separated'), []]
            ],
            economics = [
                ['currency', $t('Cost Currency Code'), ''],
                ['exchange_rate', $t('Exchange Rate'), '1'],
                ['unit_freight', $t('Freight per Unit'), '0'],
                ['unit_handling', $t('Handling per Unit'), '0'],
                ['order_freight', $t('Freight per Order'), '0'],
                ['minimum_qty', $t('Minimum Order Quantity'), '0'],
                ['reliability_percent', $t('Reliability Percent'), '100']
            ],
            crosswalk = [
                ['supplier_sku', $t('Supplier SKU'), ''],
                ['ean', $t('EAN'), ''],
                ['sku', $t('Magento SKU'), ''],
                ['pool', $t('Offer Pool Override'), '', null, true],
                ['priority', $t('Offer Priority Override'), '', null, true]
            ];

        details.append(
            summary,
            fieldset($t('Supplier and Delivery'), shipping, supplier, readonly, function (code) {
                summary.textContent = code || $t('New Supplier');
            }),
            element('p', $t('Full snapshots withdraw omitted offers. Incremental updates retain omitted offers and use explicit withdrawals. Enter outage end as a UTC timestamp such as 2027-01-01T00:00:00Z.'), 'kk-hint'),
            fieldset($t('Supplier Costs'), economics, supplier, readonly),
            pagedRows(
                $t('SKU Crosswalk'),
                $t('Map a supplier SKU or EAN to a Magento SKU. EANs retain leading zeroes.'),
                supplier.crosswalk,
                crosswalk,
                function () { return {supplier_sku: '', ean: '', sku: ''}; },
                readonly
            )
        );
        if (!readonly && retire) {
            details.append(action($t('Remove New Supplier'), retire));
        }
        return details;
    }

    function render(container, policy, readonly) {
        var panel = element('fieldset'),
            supplierList = element('div');

        function addSupplier(supplier, removable) {
            var details = supplierPanel(supplier, readonly, removable ? function () {
                policy.suppliers.splice(policy.suppliers.indexOf(supplier), 1);
                details.remove();
                panel.querySelector('button:last-child').focus();
            } : null);

            supplierList.append(details);
            return details;
        }

        container.replaceChildren(...policyFields(policy, readonly), panel);
        panel.append(element('legend', $t('Suppliers')), supplierList);
        panel.append(element('p', $t('To retire a saved supplier, turn off Supplier Enabled.'), 'kk-hint'));
        policy.suppliers.forEach(function (supplier, index) {
            var entry = addSupplier(supplier, false);

            entry.open = policy.suppliers.length === 1 && index === 0;
        });
        if (!readonly) {
            panel.append(action($t('Add Supplier'), function () {
                var supplier = {code: '', crosswalk: []},
                    details;

                policy.suppliers.push(supplier);
                details = addSupplier(supplier, true);
                details.open = true;
                details.querySelector('input').focus();
            }));
        }
    }

    return function (config, form) {
        var json = form.querySelector('#kk-policy-json'),
            visual = form.querySelector('[data-kk-policy-visual]'),
            advanced = form.querySelector('[data-kk-policy-advanced]'),
            toggle = form.querySelector('[data-kk-editor-toggle]'),
            status = form.querySelector('[data-kk-editor-status]'),
            policy;

        function showVisual() {
            try {
                policy = definition(json.value);
            } catch (error) {
                status.textContent = $t('Check the JSON and its supplier and crosswalk lists before switching to the visual editor.');
                return;
            }
            render(visual, policy, json.readOnly);
            visual.hidden = false;
            advanced.hidden = true;
            status.textContent = '';
            toggle.textContent = $t('Show Policy JSON');
        }

        function syncJson() {
            json.value = JSON.stringify(policy, null, 2);
        }

        function showAdvanced() {
            syncJson();
            visual.hidden = true;
            advanced.hidden = false;
            toggle.textContent = $t('Show Visual Editor');
        }

        form.querySelector('[data-kk-editor-mode]').hidden = false;
        toggle.textContent = $t('Show Visual Editor');
        toggle.addEventListener('click', function () {
            if (visual.hidden) {
                showVisual();
            } else {
                showAdvanced();
            }
        });
        form.addEventListener('submit', function () {
            if (!visual.hidden) {
                syncJson();
            }
        });
        showVisual();
    };
});
