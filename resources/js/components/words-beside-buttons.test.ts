import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import header from '@/pages/admin/catalog/products/product-header.tsx?raw';

const styles = readFileSync('resources/css/app.css', 'utf8');

/**
 * A long name on a phone (owner, 2027-01-02): it was squeezed to "N…" beside
 * the buttons, or pushed its card off the screen. Put right once, in `app.css`.
 */
describe('words beside what will not shrink', () => {
    it('gives words in a wrapping row room of their own', () => {
        expect(styles).toMatch(
            /\.flex-wrap > \.flex-1\.min-w-0:not\(\[class\*='basis-'\]\) \{\s*flex-basis: min\(10rem, 100%\);/,
        );
    });

    it('cuts a name inside a line of text at the edge', () => {
        expect(styles).toMatch(
            /:where\(span, a, time, code, strong\)\.truncate\s*\{\s*display: inline-block;\s*max-width: 100%;/,
        );
    });

    it('keeps a stack of cards as wide as what holds it', () => {
        expect(styles).toMatch(
            /\.grid:not\(\s*\[class\*='grid-cols-'\][^{]*:where\(\.truncate, :has\(\.truncate\)\) \{\s*min-width: 0;/,
        );
    });

    it('lets a form be narrower than its longest line', () => {
        expect(styles).toMatch(/\n    fieldset \{\s*min-width: 0;/);
    });

    it('shows two lines of a product name, its buttons under it on a phone', () => {
        expect(header).toContain('line-clamp-2');
        expect(header).toContain('max-sm:w-full');
    });
});
