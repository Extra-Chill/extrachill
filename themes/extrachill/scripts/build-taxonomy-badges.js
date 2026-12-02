#!/usr/bin/env node
/**
 * Build taxonomy-badges.css
 *
 * Concatenates theme base badge styles with generated color rules
 * from @extrachill/tokens.
 */

/**
 * External dependencies
 */
const fs = require('fs');
const path = require('path');

const baseStyles = `/*
 * Taxonomy Badges - Base Styling
 *
 * Generic badge styling followed by generated palette and term colors.
 *
 * @package ExtraChill
 * @since 2.0.0
 */

/* === Base Badge Styles === */
.taxonomy-badge {
  font-size: var(--font-size-sm);
  padding: var(--spacing-sm);
  border-radius: var(--border-radius-pill);
  font-weight: 500;
  line-height: 1;
  text-decoration: none;
  display: inline-block;
  background-color: var(--background-color);
  color: var(--link-color);
  border: 1px solid var(--border-color);
  transition: background-color 0.2s ease, color 0.2s ease, transform 0.2s ease;
}

.taxonomy-badge:hover {
  background-color: var(--link-color-hover);
  color: var(--button-text-color);
  transform: translateY(-1px);
  text-decoration: none;
}

/*
 * Badge sizes - pair with .taxonomy-badge, like .button-small|medium|large.
 * Medium is the default .taxonomy-badge size, so markup without a size class
 * renders exactly as before. Tokens only; large is big at phone width with no
 * media query.
 */
.taxonomy-badge.badge-small {
  font-size: var(--font-size-xs);
  padding: var(--spacing-xs) var(--spacing-sm);
}

.taxonomy-badge.badge-medium {
  font-size: var(--font-size-sm);
  padding: var(--spacing-sm);
}

.taxonomy-badge.badge-large {
  font-size: var(--font-size-lg);
  padding: var(--spacing-sm) var(--spacing-md);
  font-weight: 600;
}
`;

const tokensCSS = fs.readFileSync(
  path.join(__dirname, '..', 'node_modules', '@extrachill', 'tokens', 'css', 'taxonomy-badges.css'),
  'utf8'
);

const output = baseStyles + '\n' + tokensCSS;
const outPath = path.join(__dirname, '..', 'assets', 'css', 'taxonomy-badges.css');

fs.writeFileSync(outPath, output);
// eslint-disable-next-line no-console -- build-time progress output.
console.log(`Built ${outPath} (${output.split('\n').length} lines)`);
