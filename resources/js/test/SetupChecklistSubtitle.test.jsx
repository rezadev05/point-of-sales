// @vitest-environment jsdom
import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import i18n from '../i18n/index';
import SetupChecklist from '../Components/App/SetupChecklist';

vi.hoisted(() => {
    globalThis.route = (name) => `/${name}`;
});

vi.mock('@inertiajs/react', () => ({
    Link: ({ children, ...props }) => <a {...props}>{children}</a>,
}));

describe('SetupChecklist subtitle', () => {
    it('renders the done/total counts instead of raw :done/:total placeholders (id)', async () => {
        await i18n.changeLanguage('id');

        render(
            <SetupChecklist
                checklist={{ store_profile: true, category: true }}
            />,
        );

        expect(
            screen.getByText(
                '2 dari 5 langkah selesai — lengkapi untuk mulai berjualan.',
            ),
        ).toBeInTheDocument();
        expect(screen.queryByText(/:done|:total/)).not.toBeInTheDocument();
    });

    it('renders the done/total counts in English', async () => {
        await i18n.changeLanguage('en');

        render(
            <SetupChecklist
                checklist={{ store_profile: true, category: true }}
            />,
        );

        expect(
            screen.getByText(
                '2 of 5 steps complete — finish them to start selling.',
            ),
        ).toBeInTheDocument();
        expect(screen.queryByText(/:done|:total/)).not.toBeInTheDocument();
    });
});
