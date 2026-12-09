// @vitest-environment jsdom
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import Create from '../Pages/Dashboard/Customers/Create';
import Edit from '../Pages/Dashboard/Customers/Edit';

const mocks = vi.hoisted(() => ({
    pageProps: {},
    formPost: vi.fn(),
    httpGet: vi.fn(),
    toastError: vi.fn(),
}));

vi.mock('@inertiajs/react', async () => {
    const React = await import('react');

    return {
        Head: () => null,
        Link: ({ children, ...props }) => <a {...props}>{children}</a>,
        usePage: () => ({ props: mocks.pageProps }),
        useForm: (initial) => {
            const [data, setDataState] = React.useState(initial);
            const setData = React.useCallback((key, value) => {
                setDataState((previous) =>
                    typeof key === 'object'
                        ? { ...previous, ...key }
                        : { ...previous, [key]: value },
                );
            }, []);

            return {
                data,
                setData,
                post: mocks.formPost,
                processing: false,
                errors: {},
            };
        },
    };
});

vi.mock('@/Layouts/DashboardLayout', () => ({
    default: ({ children }) => <div>{children}</div>,
}));

vi.mock('@/Services/http', () => ({ get: mocks.httpGet }));

vi.mock('react-hot-toast', () => ({
    default: { success: vi.fn(), error: mocks.toastError },
}));

vi.mock('react-i18next', () => ({
    useTranslation: () => ({ t: (key) => key }),
}));

globalThis.route = (name) => `/${name}`;

const provinces = [
    { code: '32', name: 'JAWA BARAT' },
    { code: '33', name: 'JAWA TENGAH' },
];

function mockCascade() {
    mocks.httpGet.mockImplementation(async (url) => {
        if (url.includes('regions.regencies')) {
            return { data: [{ code: '3207', name: 'KABUPATEN CIAMIS' }] };
        }
        if (url.includes('regions.districts')) {
            return { data: [{ code: '320713', name: 'PAMARICAN' }] };
        }
        if (url.includes('regions.villages')) {
            return { data: [{ code: '3207132001', name: 'KERTAHAYU' }] };
        }
        return { data: [] };
    });
}

async function choose(fieldLabel, optionLabel) {
    fireEvent.click(screen.getByLabelText(fieldLabel));
    fireEvent.click(await screen.findByRole('option', { name: optionLabel }));
}

describe('Pilihan wilayah pelanggan', () => {
    beforeEach(() => {
        mocks.httpGet.mockReset();
        mocks.toastError.mockClear();
        mockCascade();
    });

    it('tambah pelanggan: provinsi s.d. kelurahan bisa dipilih berjenjang', async () => {
        mocks.pageProps = { errors: {}, provinces, tierOptions: [] };

        render(<Create />);

        await choose('Provinsi', 'JAWA BARAT');
        await waitFor(() =>
            expect(mocks.httpGet).toHaveBeenCalledWith('/regions.regencies', {
                params: { province_id: '32' },
            }),
        );

        await choose('Kota/Kabupaten', 'KABUPATEN CIAMIS');
        await waitFor(() =>
            expect(mocks.httpGet).toHaveBeenCalledWith('/regions.districts', {
                params: { regency_id: '3207' },
            }),
        );

        await choose('Kecamatan', 'PAMARICAN');
        await waitFor(() =>
            expect(mocks.httpGet).toHaveBeenCalledWith('/regions.villages', {
                params: { district_id: '320713' },
            }),
        );

        await choose('Kelurahan', 'KERTAHAYU');

        expect(screen.getByLabelText('Kelurahan')).toHaveTextContent(
            'KERTAHAYU',
        );
    });

    it('edit pelanggan: wilayah tersimpan tampil terpilih', async () => {
        mocks.pageProps = {
            errors: {},
            provinces,
            regencies: [{ code: '3207', name: 'KABUPATEN CIAMIS' }],
            districts: [{ code: '320713', name: 'PAMARICAN' }],
            villages: [{ code: '3207132001', name: 'KERTAHAYU' }],
            tierOptions: [],
        };

        render(
            <Edit
                customer={{
                    id: 3,
                    name: 'Pelanggan Wilayah',
                    no_telp: '081200000101',
                    address: 'Jl. Raya Banjarsari',
                    is_loyalty_member: false,
                    loyalty_tier: 'regular',
                    province_id: '32',
                    regency_id: '3207',
                    district_id: '320713',
                    village_id: '3207132001',
                }}
            />,
        );

        expect(screen.getByLabelText('Provinsi')).toHaveTextContent('JAWA BARAT');
        expect(screen.getByLabelText('Kota/Kabupaten')).toHaveTextContent('KABUPATEN CIAMIS');
        expect(screen.getByLabelText('Kecamatan')).toHaveTextContent('PAMARICAN');
        expect(screen.getByLabelText('Kelurahan')).toHaveTextContent(
            'KERTAHAYU',
        );
    });

    it('data wilayah kosong menampilkan petunjuk, bukan dropdown mati diam-diam', () => {
        mocks.pageProps = { errors: {}, provinces: [], tierOptions: [] };

        render(<Create />);

        expect(
            screen.getByText(/Data wilayah belum tersedia/),
        ).toBeInTheDocument();
    });
});
