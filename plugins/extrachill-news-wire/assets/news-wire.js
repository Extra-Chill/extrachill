/**
 * News Wire JavaScript
 * Handles filters and FAQ accordion for the Festival Wire archive.
 */

(function() {
    'use strict';

    document.addEventListener('DOMContentLoaded', function() {
        initFestivalFilter();
        initFaqAccordion();
    });

    /**
     * Turn each filter dropdown into a type-to-find field.
     *
     * The native select stays in the form as the submitted control, so without
     * JavaScript, or when a list is unavailable, the plain dropdown remains.
     */
    function initFestivalFilter() {
        const festivalSelect = document.getElementById('festival-filter');
        const form = festivalSelect && festivalSelect.form;

        if (!form) {
            return;
        }

        const locationSelect = document.getElementById('location-filter');
        const fields = [];
        [[festivalSelect, 'festival'], [locationSelect, 'location']].forEach(function(filter) {
            if (filter[0] && !filter[0].disabled) {
                fields.push(createFilterField(filter[0], filter[1]));
            }
        });

        form.addEventListener('submit', function(event) {
            // Check every field, so each problem shows its own message.
            const unresolved = fields.filter(function(field) {
                return !field.resolve();
            });

            if (unresolved.length) {
                event.preventDefault();
                unresolved[0].prompt();
            }
        });
    }

    /**
     * Put a combobox in front of one filter select.
     *
     * @param {HTMLSelectElement} select    Submitted control and source of the names.
     * @param {string}            itemLabel Singular name for one option.
     * @return {{resolve: Function, prompt: Function}} Submit-time checks.
     */
    function createFilterField(select, itemLabel) {
        const options = Array.from(select.options).map(function(option) {
            return {
                value: option.value,
                text: option.text,
                key: normalize(option.text),
            };
        });
        const allOption = options[0];
        const id = select.id;
        const input = document.createElement('input');
        const message = document.createElement('p');
        const status = document.createElement('div');
        const list = document.createElement('div');
        let picked = options[select.selectedIndex] || allOption;
        let shown = [];
        let activeIndex = -1;

        input.type = 'text';
        input.id = id + '-input';
        input.autocomplete = 'off';
        input.placeholder = allOption.text;
        input.value = picked.value ? picked.text : '';
        input.setAttribute('role', 'combobox');
        input.setAttribute('aria-autocomplete', 'list');
        input.setAttribute('aria-expanded', 'false');
        input.setAttribute('aria-controls', id + '-list');
        input.setAttribute('aria-describedby', id + '-message');

        message.id = id + '-message';
        message.className = 'filter-message';
        message.setAttribute('role', 'alert');

        status.className = 'screen-reader-text';
        status.setAttribute('role', 'status');

        list.id = id + '-list';
        list.className = 'filter-options';
        list.hidden = true;
        list.setAttribute('role', 'listbox');

        Array.from(select.labels).forEach(function(label) {
            label.htmlFor = input.id;
            list.setAttribute('aria-label', label.textContent);
        });
        select.hidden = true;
        // The list comes last so it opens below the message instead of over it.
        [input, message, status, list].forEach(function(element) {
            select.parentNode.appendChild(element);
        });

        function normalize(text) {
            return text.trim().replace(/\s+/g, ' ').toLowerCase();
        }

        /**
         * Names containing the typed text; "All" is only listed when nothing is typed.
         *
         * @param {string} query Normalized typed text.
         * @return {Array} Matching options.
         */
        function findMatches(query) {
            return query ? options.filter(function(option) {
                return option !== allOption && option.key.includes(query);
            }) : options;
        }

        function setMessage(text) {
            message.textContent = text;
            if (text) {
                input.setAttribute('aria-invalid', 'true');
            } else {
                input.removeAttribute('aria-invalid');
            }
        }

        function setActive(index) {
            activeIndex = index;
            Array.from(list.children).forEach(function(element, elementIndex) {
                element.setAttribute('aria-selected', elementIndex === index ? 'true' : 'false');
            });
            if (index < 0) {
                input.removeAttribute('aria-activedescendant');
                return;
            }
            input.setAttribute('aria-activedescendant', list.children[index].id);
            list.children[index].scrollIntoView({ block: 'nearest' });
        }

        function closeList() {
            list.hidden = true;
            input.setAttribute('aria-expanded', 'false');
            setActive(-1);
        }

        function openList(query) {
            shown = findMatches(query);
            list.replaceChildren();
            shown.forEach(function(option, index) {
                const element = document.createElement('div');
                element.id = id + '-option-' + index;
                element.className = 'filter-option';
                element.setAttribute('role', 'option');
                element.textContent = option.text;
                element.addEventListener('click', function() {
                    pick(option);
                });
                list.appendChild(element);
            });
            list.hidden = shown.length === 0;
            input.setAttribute('aria-expanded', shown.length ? 'true' : 'false');
            setActive(-1);
        }

        function pick(option) {
            picked = option;
            select.value = option.value;
            input.value = option.value ? option.text : '';
            status.textContent = '';
            setMessage('');
            closeList();
        }

        /** After a pick, reopening offers every name rather than only the current one. */
        function openForBrowsing() {
            openList(picked ? '' : normalize(input.value));
        }

        /** Match the typed text to one option. Returns false after showing why it could not. */
        function resolve() {
            const query = normalize(input.value);
            if (picked || !query) {
                pick(picked || allOption);
                return true;
            }

            const exact = options.filter(function(option) {
                return option.key === query;
            });
            const matches = exact.length ? exact : findMatches(query);
            if (matches.length === 1) {
                pick(matches[0]);
                return true;
            }

            const typed = '“' + input.value.trim() + '”';
            setMessage(matches.length
                ? typed + ' matches ' + matches.length + ' ' + itemLabel + 's. Pick one from the list.'
                : 'No ' + itemLabel + ' matches ' + typed + '. Check the spelling, or clear the field to see every ' + itemLabel + '.');
            return false;
        }

        /** Return the reader to this field with its choices open. */
        function prompt() {
            input.focus();
            openForBrowsing();
        }

        input.addEventListener('focus', function() {
            // Typing replaces the current name.
            input.select();
        });
        input.addEventListener('click', function() {
            if (list.hidden) {
                openForBrowsing();
            }
        });
        input.addEventListener('blur', closeList);
        list.addEventListener('mousedown', function(event) {
            // Keep focus in the field, so the list stays open for the click.
            event.preventDefault();
        });

        input.addEventListener('input', function() {
            const query = normalize(input.value);
            picked = null;
            setMessage('');
            openList(query);
            const count = query ? shown.length : shown.length - 1;
            status.textContent = count + ' ' + itemLabel + (count === 1 ? '' : 's') + ' found.';
        });

        input.addEventListener('keydown', function(event) {
            if (event.isComposing) {
                return;
            }
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                const step = event.key === 'ArrowDown' ? 1 : -1;
                if (list.hidden) {
                    openForBrowsing();
                }
                if (shown.length) {
                    const start = activeIndex < 0 && step < 0 ? 0 : activeIndex;
                    setActive((start + step + shown.length) % shown.length);
                }
            } else if (event.key === 'Enter' && activeIndex >= 0) {
                // Pick the highlighted name. The next Enter applies the filters.
                event.preventDefault();
                pick(shown[activeIndex]);
            } else if (event.key === 'Escape' && !list.hidden) {
                event.preventDefault();
                closeList();
            }
        });

        return { resolve, prompt };
    }

    /**
     * Initialize FAQ Accordion functionality
     */
    function initFaqAccordion() {
        const accordionContainer = document.querySelector('.faq-accordion');
        if (!accordionContainer) {
            return;
        }

        const faqQuestions = accordionContainer.querySelectorAll('.faq-question');

        faqQuestions.forEach(function(button) {
            button.addEventListener('click', function() {
                const answerId = button.getAttribute('aria-controls');
                const answer = document.getElementById(answerId);

                if (!answer) {
                    return;
                }

                const isExpanded = button.getAttribute('aria-expanded') === 'true';

                button.setAttribute('aria-expanded', !isExpanded);
                answer.hidden = isExpanded;
            });
        });
    }

})();
