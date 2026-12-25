import folders from './folders';
import setupEditor from './tiptap';
import floatingUiDropdown from './tiptap-dropdown.js';
import tiptapExpandable from './tiptap-expandable.js';
import workTime from './work-time.js';
import calendar from './calendar.js';
import dashboard from './dashboard';
import signature from './signature-pad.js';
import addressMap from './address-map';
import filePond from './file-pond';
import templateOutlet from './template-outlet';
import sort from '@alpinejs/sort';
import collapse from '@alpinejs/collapse';
import navigationSpinner from './navigation-spinner.js';
import wireNavigation from './wire-navigation.js';
import teleportRestore from './teleport-restore.js';
import comments from './comments.js';
import pillbox from './pillbox.js';
import familyTree from './family-tree.js';
import documentScanner from './document-scanner.js';
import validationErrors from './validation-errors.js';
import selectComponent from './tallstackui/select.js';
import toastComponent from './tallstackui/toast.js';
import nuxbe from '../nuxbe.js';

import { Calendar } from 'fullcalendar';
import allLocales from 'fullcalendar/locales-all';
import dayGridPlugin from 'fullcalendar/daygrid';
import timeGridPlugin from 'fullcalendar/timegrid';
import listPlugin from 'fullcalendar/list';
import interactionPlugin from 'fullcalendar/interaction';
import classicThemePlugin from 'fullcalendar/themes/classic';
import dayjs from 'dayjs';
import utc from 'dayjs/plugin/utc';
import isoWeek from 'dayjs/plugin/isoWeek';

dayjs.extend(utc);
dayjs.extend(isoWeek);

window.dayjs = dayjs;
window.calendar = calendar;
window.setupEditor = setupEditor;
window.floatingUiDropdown = floatingUiDropdown;
window.tiptapExpandable = tiptapExpandable;
window.workTime = workTime;
window.dashboard = dashboard;
window.addressMap = addressMap;
window.signature = signature;
window.familyTree = familyTree;
window.documentScanner = documentScanner;
window.filePond = filePond;
window.$tallstackuiSelect = selectComponent;
window.$tallstackuiToast = toastComponent;

window.Calendar = Calendar;
window.dayGridPlugin = dayGridPlugin;
window.timeGridPlugin = timeGridPlugin;
window.listPlugin = listPlugin;
window.interactionPlugin = interactionPlugin;
window.classicThemePlugin = classicThemePlugin;
window.allLocales = allLocales;

navigationSpinner();

const resolveModelId = (el) => () => {
    const root = el.closest('[wire\\:id]');

    if (!root || !window.Livewire) {
        return null;
    }

    const wire = window.Livewire.find(root.getAttribute('wire:id'));
    const bindingAttr = root
        .getAttributeNames()
        .find((name) => name.startsWith('wire:model'));
    const binding = bindingAttr ? root.getAttribute(bindingAttr) : null;

    if (binding && wire?.$parent) {
        // wire:model on a child component is evaluated in the parent's scope,
        // whether or not it carries an explicit "$parent." prefix.
        const prop = binding.startsWith('$parent.')
            ? binding.slice('$parent.'.length)
            : binding;
        const value = wire.$parent.get(prop);

        if (value !== undefined && value !== null) {
            return value;
        }
    }

    return wire?.get('modelId') ?? null;
};

const registerFluxAlpine = () => {
    window.Alpine.plugin(sort);
    window.Alpine.plugin(collapse);
    window.Alpine.plugin(nuxbe);
    window.Alpine.directive('template-outlet', templateOutlet);
    window.Alpine.magic('resolveModelId', resolveModelId);
    window.Alpine.data('folder_tree', folders);
    window.Alpine.data('comments', comments);
    window.Alpine.data('pillbox', pillbox);
};

if (window.Alpine?.version) {
    registerFluxAlpine();
} else {
    window.addEventListener('alpine:init', registerFluxAlpine);
}

document.addEventListener('livewire:navigated', wireNavigation, { once: true });
document.addEventListener('livewire:navigated', teleportRestore);

document.addEventListener('livewire:init', () => {
    wireNavigation();
    validationErrors();

    Livewire.hook('navigate.request', ({ options }) => {
        options.headers['X-Flux-Persisted'] = [
            ...document.querySelectorAll('[x-persist]'),
        ]
            .filter((element) => element.children.length > 0)
            .map((element) => element.getAttribute('x-persist'))
            .join(',');
    });

    Livewire.hook('request', ({ fail }) => {
        fail(({ status, preventDefault }) => {
            if (status === 419) {
                window.location.reload();

                preventDefault();
            }
        });
    });

    Livewire.directive('flux-confirm', (context) => {
        const { el, directive, component, cleanup } = context;
        let type = directive.modifiers.includes('type')
            ? directive.modifiers[directive.modifiers.indexOf('type') + 1]
            : 'info';

        if (!['success', 'error', 'warning', 'info'].includes(type)) {
            type = 'info';
        }

        let promptAppend = directive.modifiers.includes('prompt')
            ? '<div>\n' +
              '    <div class="relative mt-1 rounded-md shadow-xs">\n' +
              '    <div class="focus:ring-primary-600 focus-within:focus:ring-primary-600 focus-within:ring-primary-600 dark:focus-within:ring-primary-600 flex rounded-md ring-1 transition focus-within:ring-2 dark:ring-dark-600 dark:text-dark-300 text-gray-600 ring-gray-300 dark:bg-dark-800 bg-white">\n' +
              '        <input id="prompt-value" class="dark:placeholder-dark-400 w-full rounded-md border-0 bg-transparent py-1.5 ring-0 placeholder:text-gray-400 focus:outline-hidden focus:ring-transparent sm:text-sm sm:leading-6">\n' +
              '    </div>\n' +
              '    </div>\n' +
              '</div>'
            : directive.modifiers.includes('id')
              ? directive.modifiers[directive.modifiers.indexOf('id') + 1]
              : null;

        // Convert sanitized linebreaks ("\n") to real line breaks...
        let message = directive.expression.replaceAll('\\n', '\n').split('|');
        let title = message.shift();
        let description =
            (message[0] ? '<div>' + message[0] + '</div>' : '') +
            (promptAppend ? '<div>' + promptAppend + '</div>' : '');
        let cancelLabel =
            message[1] ?? window.translations?.['Cancel'] ?? 'Cancel';
        let confirmLabel =
            message[2] ?? window.translations?.['Confirm'] ?? 'Confirm';

        if (title === '')
            title = window.translations?.['Are you sure?'] ?? 'Are you sure?';

        el.__livewire_confirm = (action) => {
            $tsui
                .interaction('dialog')
                .wireable(component.id)
                [type](title, description)
                .confirm(confirmLabel, () => {
                    // Livewire 4's own evaluator resolves unknown identifiers
                    // against $wire, which breaks expressions like
                    // addTag($nuxbe.promptValue()). Evaluate through Alpine
                    // instead, where $wire, magics and x-for scope all work.
                    const expression = el.getAttribute('wire:click');

                    if (expression) {
                        window.Alpine.evaluate(
                            el,
                            expression.trimStart().startsWith('$wire.')
                                ? expression
                                : '$wire.' + expression,
                        );

                        return;
                    }

                    action();
                })
                .cancel(cancelLabel)
                .send();
        };

        // Livewire asks __livewire_confirm for wire:click only, a click handled by Alpine is held back here
        const hasAlpineClick = [...el.attributes].some(({ name }) =>
            /^(x-on:|@)click(\.|$)/.test(name),
        );

        if (el.hasAttribute('wire:click') || !hasAlpineClick) {
            return;
        }

        let isConfirmed = false;
        const holdClick = (event) => {
            if (isConfirmed) {
                return;
            }

            event.preventDefault();
            event.stopImmediatePropagation();

            el.__livewire_confirm(() => {
                isConfirmed = true;

                try {
                    el.click();
                } finally {
                    isConfirmed = false;
                }
            });
        };

        el.addEventListener('click', holdClick, { capture: true });
        cleanup(() =>
            el.removeEventListener('click', holdClick, { capture: true }),
        );
    });
});
