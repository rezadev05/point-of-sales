// @vitest-environment jsdom
import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import TableFilters from '../Components/DineIn/TableFilters';

vi.mock('react-i18next', () => ({
    useTranslation: () => ({
        t: (key) => (key === 'common.buttons.search' ? 'Cari' : key),
    }),
}));

const baseProps = {
    showFilters: true,
    areas: [{ id: 1, name: 'Dalam' }],
    filterData: { area_id: '', is_active: 'all', occupancy: 'all' },
    hasActiveFilters: false,
    onChange: vi.fn(),
    onApply: vi.fn(),
    onReset: vi.fn(),
};

describe('TableFilters dropdown', () => {
    it('panel tidak tampil saat showFilters false', () => {
        render(<TableFilters {...baseProps} showFilters={false} />);

        expect(screen.queryByLabelText('Filter meja')).not.toBeInTheDocument();
    });

    it('dropdown area menyediakan Tanpa Area yang memfilter meja tanpa area', () => {
        const onChange = vi.fn();
        render(<TableFilters {...baseProps} onChange={onChange} />);

        fireEvent.click(screen.getByRole('combobox', { name: 'Filter area meja' }));
        fireEvent.click(screen.getByRole('option', { name: 'Tanpa Area' }));

        expect(onChange).toHaveBeenCalledWith('area_id', 'none');
    });

    it('menampilkan Tanpa Area terpilih saat filterData area_id none', () => {
        render(
            <TableFilters
                {...baseProps}
                filterData={{ area_id: 'none', is_active: 'all', occupancy: 'all' }}
                hasActiveFilters
            />,
        );

        expect(screen.getByRole('combobox', { name: 'Filter area meja' })).toHaveTextContent(
            'Tanpa Area',
        );
    });

    it('dropdown status dan okupansi meneruskan nilai filter yang sama', () => {
        const onChange = vi.fn();
        render(<TableFilters {...baseProps} onChange={onChange} />);

        fireEvent.click(screen.getByRole('combobox', { name: 'Filter status meja' }));
        fireEvent.click(screen.getByRole('option', { name: 'Aktif' }));
        fireEvent.click(screen.getByRole('combobox', { name: 'Filter okupansi meja' }));
        fireEvent.click(screen.getByRole('option', { name: 'Terisi' }));

        expect(onChange).toHaveBeenCalledWith('is_active', 'active');
        expect(onChange).toHaveBeenCalledWith('occupancy', 'occupied');
    });

    it('tombol Cari menerapkan filter dan tombol reset hanya muncul saat filter aktif', () => {
        const onApply = vi.fn((event) => event.preventDefault());
        const onReset = vi.fn();
        const { rerender } = render(
            <TableFilters {...baseProps} onApply={onApply} onReset={onReset} />,
        );

        expect(screen.queryByRole('button', { name: 'Reset filter' })).not.toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: /Cari/ }));
        expect(onApply).toHaveBeenCalled();

        rerender(
            <TableFilters {...baseProps} hasActiveFilters onApply={onApply} onReset={onReset} />,
        );
        fireEvent.click(screen.getByRole('button', { name: 'Reset filter' }));
        expect(onReset).toHaveBeenCalled();
    });
});
