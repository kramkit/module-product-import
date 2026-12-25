define(['mage/translate'], function ($t) {
    'use strict';

    return function (config, form) {
        var steps = form.querySelector('[data-flow-steps]'),
            template = form.querySelector('[data-flow-template]'),
            add = form.querySelector('[data-flow-add]');

        function updateSteps() {
            var rows = Array.from(steps.children);
            add.disabled = rows.length >= config.maxSteps;
            rows.forEach(function (row, index) {
                var profile = row.querySelector('[data-field="profile_id"]'),
                    source = row.querySelector('[data-field="source"]'),
                    remote = profile.selectedOptions[0] && profile.selectedOptions[0].dataset.configuredRemote === '1',
                    fields = row.querySelector('[data-flow-mask]'),
                    masked,
                    path = row.querySelector('[data-flow-directory]');

                Array.from(source.options).forEach(function (option) {
                    option.disabled = remote && option.value !== 'profile';
                });
                if (remote) {
                    source.value = 'profile';
                }
                masked = source.value !== 'profile';
                fields.hidden = !masked;
                path.textContent = $t('Inbox directory: %1').replace('%1',
                    'var/import/kramkit_product_import/automation/' + (config.workflow || '{workflow_id}') + '/' + (index + 1) + '/inbox');
                Array.from(row.querySelectorAll('[data-field]')).forEach(function (input) {
                    input.name = 'workflow[steps][' + index + '][' + input.dataset.field + ']';
                    if (input.dataset.field === 'mask' || input.dataset.field === 'archive') {
                        input.disabled = !masked;
                        input.required = masked && input.dataset.field === 'mask';
                    }
                });
                row.querySelector('[data-flow-move="up"]').disabled = index === 0;
                row.querySelector('[data-flow-move="down"]').disabled = index === rows.length - 1;
                row.querySelector('[data-flow-remove]').disabled = rows.length === 1;
            });
        }

        function updateChannel(checkbox) {
            Array.from(checkbox.closest('[data-flow-channel]').querySelectorAll('[data-channel-field]')).forEach(function (input) {
                input.disabled = !checkbox.checked;
                if (!checkbox.checked) {
                    input.value = '';
                }
            });
        }

        add.addEventListener('click', function () {
            if (steps.children.length < config.maxSteps) {
                steps.appendChild(template.content.cloneNode(true));
                updateSteps();
                steps.lastElementChild.querySelector('select').focus();
            }
        });
        steps.addEventListener('click', function (event) {
            var button = event.target.closest('button'),
                row = button && button.closest('[data-flow-step]'),
                focus;
            if (!row || button.disabled) {
                return;
            }
            if (button.hasAttribute('data-flow-remove')) {
                focus = row.nextElementSibling || row.previousElementSibling;
                row.remove();
                focus.querySelector('select').focus();
            } else if (button.dataset.flowMove === 'up' && row.previousElementSibling) {
                steps.insertBefore(row, row.previousElementSibling);
                row.querySelector('select').focus();
            } else if (button.dataset.flowMove === 'down' && row.nextElementSibling) {
                steps.insertBefore(row.nextElementSibling, row);
                row.querySelector('select').focus();
            }
            updateSteps();
        });
        steps.addEventListener('change', updateSteps);
        Array.from(form.querySelectorAll('[data-flow-channel-enabled]')).forEach(function (checkbox) {
            updateChannel(checkbox);
            checkbox.addEventListener('change', function () {
                updateChannel(checkbox);
            });
        });
        updateSteps();
    };
});
