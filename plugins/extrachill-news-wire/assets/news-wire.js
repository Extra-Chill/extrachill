/**
 * News Wire JavaScript
 * Handles the FAQ accordion on the News Wire archive.
 */

(function() {
    'use strict';

    document.addEventListener('DOMContentLoaded', function() {
        initFaqAccordion();
    });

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
