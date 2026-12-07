// @vitest-environment jsdom
import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import InsightsFilters from '../Components/Reports/InsightsFilters';

describe('InsightsFilters', () => {
    const defaultProps = {
        showFilters: true,
        filterData: {
            start_date: '',
            end_date: '',
            cashier_id: '',
            customer_id: '',
            category_id: '',
        },
        cashiers: [{ id: 1, name: 'Kasir A' }],
        customers: [{ id: 1, name: 'Pelanggan A' }],
        categories: [{ id: 1, name: 'Makanan' }],
        selectedCashier: null,
        selectedCustomer: null,
        selectedCategory: null,
        setSelectedCashier: vi.fn(),
        setSelectedCustomer: vi.fn(),
        setSelectedCategory: vi.fn(),
        handleChange: vi.fn(),
        applyFilters: (event) => event.preventDefault(),
        resetFilters: vi.fn(),
        hasActiveFilters: false,
    };

    it('renders with all selections null without crashing when filters are shown', () => {
        // Regresi: displayValue Combobox Kategori memanggil option.name tanpa
        // null-check, sehingga Headless UI melempar TypeError saat nilainya
        // null dan seluruh halaman Insights blank ketika tombol Filter diklik.
        render(<InsightsFilters {...defaultProps} />);

        expect(screen.getByText('Tanggal Mulai')).toBeInTheDocument();
        expect(screen.getByPlaceholderText('Semua kasir')).toBeInTheDocument();
        expect(screen.getByPlaceholderText('Semua pelanggan')).toBeInTheDocument();
        expect(screen.getByPlaceholderText('Semua kategori')).toBeInTheDocument();
        expect(screen.getByText('Terapkan')).toBeInTheDocument();
    });

    it('renders with selected cashier, customer, and category', () => {
        render(
            <InsightsFilters
                {...defaultProps}
                selectedCashier={{ id: 1, name: 'Kasir A' }}
                selectedCustomer={{ id: 1, name: 'Pelanggan A' }}
                selectedCategory={{ id: 1, name: 'Makanan' }}
            />,
        );

        expect(screen.getByDisplayValue('Kasir A')).toBeInTheDocument();
        expect(screen.getByDisplayValue('Pelanggan A')).toBeInTheDocument();
        expect(screen.getByDisplayValue('Makanan')).toBeInTheDocument();
    });

    it('renders nothing when filters are hidden', () => {
        const { container } = render(<InsightsFilters {...defaultProps} showFilters={false} />);

        expect(container).toBeEmptyDOMElement();
    });
});
