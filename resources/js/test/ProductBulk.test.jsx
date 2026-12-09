// @vitest-environment jsdom
import { fireEvent, render, screen } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import ProductsIndex from "../Pages/Dashboard/Products/Index";
import BulkCreate from "../Pages/Dashboard/Products/BulkCreate";

const mocks = vi.hoisted(() => ({
    routerGet: vi.fn(),
    routerPost: vi.fn(),
    routerDelete: vi.fn(),
}));

vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    Link: ({ children, href, ...props }) => (
        <a href={href} {...props}>
            {children}
        </a>
    ),
    router: {
        get: (...args) => mocks.routerGet(...args),
        post: (...args) => mocks.routerPost(...args),
        delete: (...args) => mocks.routerDelete(...args),
    },
    usePage: () => ({ props: { flash: {}, auth: { permissions: [] } } }),
}));

vi.mock("@/Layouts/DashboardLayout", () => ({
    default: ({ children }) => <div>{children}</div>,
}));

vi.mock("@/Components/Barcode/BarcodePrintModal", () => ({
    default: () => null,
}));

vi.mock("@/Components/App/Pagination", () => ({
    default: () => null,
}));

vi.mock("@/Utils/authorization", () => ({
    useAuthorization: () => ({ can: () => true }),
}));

vi.mock("react-hot-toast", () => ({
    default: { success: vi.fn(), error: vi.fn() },
}));

vi.mock("react-i18next", () => ({
    useTranslation: () => ({ t: (key) => key }),
}));

globalThis.route = (name, id) => (id ? `/${name}/${id}` : `/${name}`);

const categories = [
    { id: 1, name: "Ayam" },
    { id: 2, name: "Minuman" },
];
const units = [{ id: 1, code: "PCS", symbol: "pcs" }];

const products = {
    data: [
        {
            id: 1,
            title: "Ayam Crispy",
            category: { name: "Ayam" },
            buy_price: 5000,
            sell_price: 9000,
            stock: 10,
            image: null,
        },
        {
            id: 2,
            title: "Es Teh",
            category: { name: "Minuman" },
            buy_price: 1000,
            sell_price: 3000,
            stock: 20,
            image: null,
        },
    ],
    links: [],
    total: 2,
    current_page: 1,
    per_page: 10,
    last_page: 1,
};

describe("Produk massal", () => {
    beforeEach(() => {
        mocks.routerGet.mockClear();
        mocks.routerPost.mockClear();
        mocks.routerDelete.mockClear();
    });

    it("tambah massal: baris bisa ditambah, diduplikat, dan dikurangi", () => {
        render(
            <BulkCreate categories={categories} units={units} defaultTaxRate={11} />
        );

        expect(screen.getByLabelText("Nama produk baris 3")).toBeInTheDocument();
        expect(screen.queryByLabelText("Nama produk baris 4")).not.toBeInTheDocument();

        fireEvent.click(screen.getByRole("button", { name: "Tambah Baris" }));
        expect(screen.getByLabelText("Nama produk baris 4")).toBeInTheDocument();

        fireEvent.change(screen.getByLabelText("Nama produk baris 1"), {
            target: { value: "Ayam BBQ" },
        });
        fireEvent.click(screen.getByLabelText("Duplikat baris 1"));
        expect(screen.getByLabelText("Nama produk baris 5")).toBeInTheDocument();
        expect(screen.getByLabelText("Nama produk baris 2")).toHaveValue("Ayam BBQ");

        fireEvent.click(screen.getByLabelText("Hapus baris 5"));
        expect(screen.queryByLabelText("Nama produk baris 5")).not.toBeInTheDocument();
    });

    it("filter kategori + sortir stok diterapkan lewat Cari", () => {
        render(
            <ProductsIndex products={products} categories={categories} filters={{}} />
        );

        expect(screen.queryByLabelText("Filter kategori produk")).not.toBeInTheDocument();
        fireEvent.click(screen.getByRole("button", { name: /Filter/ }));

        fireEvent.click(screen.getByLabelText("Filter kategori produk"));
        fireEvent.click(screen.getByRole("option", { name: "Minuman" }));
        fireEvent.click(screen.getByLabelText("Sortir produk"));
        fireEvent.click(screen.getByRole("option", { name: "Stok Tertinggi" }));
        fireEvent.click(screen.getByRole("button", { name: /Cari/ }));

        expect(mocks.routerGet).toHaveBeenCalledWith(
            "/products.index",
            expect.objectContaining({ category_id: "2", sort: "stock_desc" })
        );
    });

    it("hapus massal mengirim id produk terpilih", () => {
        render(
            <ProductsIndex products={products} categories={categories} filters={{}} />
        );

        fireEvent.click(screen.getByLabelText("Pilih Ayam Crispy"));
        fireEvent.click(screen.getByLabelText("Pilih Es Teh"));
        fireEvent.click(
            screen.getByRole("button", { name: /Hapus Terpilih \(2\)/ })
        );
        fireEvent.click(screen.getByRole("button", { name: "Hapus" }));

        expect(mocks.routerDelete).toHaveBeenCalledWith(
            "/products.bulk-destroy",
            expect.objectContaining({ data: { ids: [1, 2] } })
        );
    });
});
