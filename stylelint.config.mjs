/**
 * MinePOS CSS lint.
 *
 * Tailwind is allowed only in the Filament theme (`resources/css/filament/**`);
 * the app surface is native CSS + design tokens.
 *
 * Temporary exclusions: `cashier*.css` and `system/customer.css` still contain
 * legacy hex/`!important` values owned by L-CASHIER/L-CUSTOMER. P8-13/P8-14
 * migrate those files and then remove these entries.
 */
export default {
    extends: ['stylelint-config-standard'],
    ignoreFiles: ['resources/css/cashier.css', 'resources/css/cashier-mobile.css', 'resources/css/system/customer.css'],
    rules: {
        'color-no-hex': true,
        'declaration-no-important': true,
        'selector-max-id': 0,
        'selector-class-pattern':
            '^[a-z][a-z0-9]*(?:-[a-z0-9]+)*(?:__[a-z0-9]+(?:-[a-z0-9]+)*)?(?:--[a-z0-9]+(?:-[a-z0-9]+)*)?$',
        'custom-property-pattern': '^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$',

        /* Legacy rgba()/comma notation is intentional for older WebViews. */
        'color-function-notation': null,
        'color-function-alias-notation': null,
        'alpha-value-notation': null,

        /* Tailwind's `@import "tailwindcss"` must stay a string import. */
        'import-notation': null,

        /* Grouped DS selectors intentionally order base and state rules. */
        'no-descending-specificity': null,

        /* -webkit-backdrop-filter is required by the Safari target. */
        'property-no-vendor-prefix': [true, { ignoreProperties: ['backdrop-filter', '-webkit-backdrop-filter'] }],
    },
    overrides: [
        {
            files: ['resources/css/system/tokens.css'],
            rules: {
                /* Token palette is the single place raw hex is allowed. */
                'color-no-hex': null,
                /* Blank lines separate palette groups. */
                'custom-property-empty-line-before': null,
            },
        },
        {
            files: ['resources/css/filament/**/*.css'],
            rules: {
                /* Filament keeps its own Tailwind palette and financial table. */
                'color-no-hex': null,
                'declaration-no-important': null,
                'color-hex-length': null,
                'at-rule-no-unknown': null,
                /* Filament files are not reformatted by this lane. */
                'comment-empty-line-before': null,
                'rule-empty-line-before': null,
                'selector-not-notation': null,
                'media-feature-range-notation': null,
            },
        },
    ],
};
