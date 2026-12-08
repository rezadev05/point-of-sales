// @vitest-environment jsdom
import { fireEvent, render, screen } from "@testing-library/react";
import { describe, expect, it, vi } from "vitest";
import ModifierModal from "../Components/POS/ModifierModal";
import SplitBillModal from "../Components/DineIn/SplitBillModal";

vi.mock("@inertiajs/react", () => ({
    router: { post: vi.fn() },
}));

vi.mock("react-i18next", () => ({
    useTranslation: () => ({
        t: (key) => key,
        i18n: { language: "id", changeLanguage: vi.fn() },
    }),
}));

const product = {
    id: 1,
    title: "Burger",
    sell_price: 10000,
    has_modifiers: true,
    modifier_groups: [
        {
            id: 10,
            name: "Tambahan",
            selection_type: "multiple",
            min_select: 0,
            max_select: null,
            modifiers: [
                { id: 101, name: "Tambah Keju", price_delta: 3000, is_default: false },
            ],
        },
    ],
};

describe("Qty modifier di ModifierModal", () => {
    it("stepper menambah qty, total harga x qty, payload membawa qty", () => {
        const onConfirm = vi.fn();
        render(
            <ModifierModal
                show
                product={product}
                unit={null}
                onClose={vi.fn()}
                onConfirm={onConfirm}
            />
        );

        fireEvent.click(screen.getByLabelText("Tambah Keju"));
        expect(screen.getByLabelText("Tambah Keju")).toBeChecked();

        fireEvent.click(screen.getByRole("button", { name: "Tambah qty Tambah Keju" }));
        // Checkbox tidak ikut ter-toggle oleh stepper.
        expect(screen.getByLabelText("Tambah Keju")).toBeChecked();
        // Harga opsi tampil x2: Rp6.000.
         expect(screen.getAllByText(/6\.000/).length).toBeGreaterThan(0);

        fireEvent.click(screen.getByRole("button", { name: "Tambah ke Keranjang" }));
        expect(onConfirm).toHaveBeenCalledWith(
            expect.objectContaining({
                modifierIds: [101],
                modifiers: [{ id: 101, qty: 2 }],
            })
        );
    });

    it("qty minimal 1 untuk modifier terpilih", () => {
        const onConfirm = vi.fn();
        render(
            <ModifierModal
                show
                product={product}
                unit={null}
                onClose={vi.fn()}
                onConfirm={onConfirm}
            />
        );

        fireEvent.click(screen.getByLabelText("Tambah Keju"));
        const minus = screen.getByRole("button", { name: "Kurangi qty Tambah Keju" });
        expect(minus).toBeDisabled();

        fireEvent.click(screen.getByRole("button", { name: "Tambah ke Keranjang" }));
        expect(onConfirm).toHaveBeenCalledWith(
            expect.objectContaining({ modifiers: [{ id: 101, qty: 1 }] })
        );
    });

    it("total baris dine-in: harga satuan x qty + total modifier per baris", () => {
        // Contoh Reza: Ayam 13.000 x2 + Saus BBQ 4.000 x2 = 34.000.
        render(
            <SplitBillModal
                show
                bill={{
                    id: 1,
                    sequence: 1,
                    items: [
                        {
                            id: 5,
                            qty: 2,
                            price: 13000,
                            modifier_total: 8000,
                            voided_at: null,
                            product: { title: "Ayam Crispy BBQ" },
                        },
                    ],
                }}
                onClose={vi.fn()}
            />
        );

        expect(screen.getAllByText(/34\.000/).length).toBeGreaterThan(0);
        expect(screen.queryByText(/42\.000/)).toBeNull();
    });
});
