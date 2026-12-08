// @vitest-environment jsdom
import { fireEvent, render, screen } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import ModifierModal from "../Components/POS/ModifierModal";
import DineMenu from "../Pages/Public/DineMenu";
import DineOrderStatus from "../Pages/Public/DineOrderStatus";
import { ThemeSwitcherProvider, useTheme } from "../Context/ThemeSwitcherContext";

vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    router: { post: vi.fn() },
}));

vi.mock("react-hot-toast", () => ({
    default: { success: vi.fn(), error: vi.fn() },
}));

vi.mock("react-i18next", () => ({
    useTranslation: () => ({
        t: (key) => key,
        i18n: { language: "id", changeLanguage: vi.fn() },
    }),
}));

globalThis.route = (name, params) => `/${name}/${params ?? ""}`;

const product = {
    id: 1,
    title: "Ayam Crispy",
    sell_price: 13000,
    has_modifiers: true,
    modifier_groups: [
        {
            id: 10,
            name: "Saus",
            selection_type: "multiple",
            min_select: 0,
            max_select: null,
            modifiers: [
                { id: 101, name: "Saus Keju", price_delta: 3000, is_default: false },
                { id: 102, name: "Saus BBQ", price_delta: 2000, is_default: false },
            ],
        },
        {
            id: 11,
            name: "Level Pedas",
            selection_type: "single",
            min_select: 1,
            max_select: 1,
            modifiers: [
                { id: 111, name: "Tidak Pedas", price_delta: 0, is_default: true },
                { id: 112, name: "Pedas", price_delta: 0, is_default: false },
            ],
        },
    ],
};

function mockDeviceDark(matches) {
    window.matchMedia = vi.fn().mockImplementation((query) => ({
        matches,
        media: query,
        addEventListener: vi.fn(),
        removeEventListener: vi.fn(),
        addListener: vi.fn(),
        removeListener: vi.fn(),
    }));
}

beforeEach(() => {
    localStorage.clear();
    document.body.classList.remove("dark", "light");
    mockDeviceDark(false);
});

describe("ModifierModal di menu tamu (tanpa initialModifierIds)", () => {
    it("checkbox/radio modifier bisa diklik, catatan bisa diisi, payload terkirim", () => {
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

        const keju = screen.getByLabelText("Saus Keju");
        fireEvent.click(keju);
        expect(keju).toBeChecked();

        const pedas = screen.getByLabelText("Pedas");
        fireEvent.click(pedas);
        expect(pedas).toBeChecked();
        // Pilihan checkbox sebelumnya tidak ikut ke-reset.
        expect(screen.getByLabelText("Saus Keju")).toBeChecked();

        const note = screen.getByPlaceholderText("Contoh: tanpa es, gula setengah");
        fireEvent.change(note, { target: { value: "saus dipisah" } });
        expect(note).toHaveValue("saus dipisah");

        fireEvent.click(screen.getByRole("button", { name: "Tambah ke Keranjang" }));
        expect(onConfirm).toHaveBeenCalledWith(
            expect.objectContaining({
                modifierIds: expect.arrayContaining([101, 112]),
                note: "saus dipisah",
            })
        );
    });
});

describe("Tema halaman tamu dine-in", () => {
    function ThemeProbe() {
        const { darkMode, themeSwitcher } = useTheme();
        return (
            <button type="button" onClick={themeSwitcher}>
                {darkMode ? "dark" : "light"}
            </button>
        );
    }

    it("mengikuti preferensi device bila belum ada pilihan tersimpan", () => {
        mockDeviceDark(true);
        render(
            <ThemeSwitcherProvider>
                <ThemeProbe />
            </ThemeSwitcherProvider>
        );

        expect(screen.getByRole("button", { name: "dark" })).toBeInTheDocument();
        expect(document.body.classList.contains("dark")).toBe(true);
        // Default device tidak langsung dikunci sebagai pilihan tersimpan.
        expect(localStorage.getItem("darkMode")).toBeNull();
    });

    it("pilihan tersimpan menang atas device dan toggle menyimpannya", () => {
        mockDeviceDark(true);
        localStorage.setItem("darkMode", "false");
        render(
            <ThemeSwitcherProvider>
                <ThemeProbe />
            </ThemeSwitcherProvider>
        );

        const toggle = screen.getByRole("button", { name: "light" });
        expect(document.body.classList.contains("dark")).toBe(false);

        fireEvent.click(toggle);
        expect(screen.getByRole("button", { name: "dark" })).toBeInTheDocument();
        expect(localStorage.getItem("darkMode")).toBe("true");
        expect(document.body.classList.contains("dark")).toBe(true);
    });

    it("menu tamu tanpa tombol Kembali dan punya toggle tema", () => {
        render(
            <ThemeSwitcherProvider>
                <DineMenu
                    table={{ id: 1, token: "token-meja", name: "SMB-002", area_name: null }}
                    categories={[]}
                    products={[product]}
                    selfOrderEnabled
                    storeName="D'Celup Chicken Crispy"
                />
            </ThemeSwitcherProvider>
        );

        expect(screen.queryByRole("button", { name: "Kembali" })).not.toBeInTheDocument();
        expect(screen.getByTitle("nav.themeToDark")).toBeInTheDocument();
        expect(screen.getByText("D'Celup Chicken Crispy")).toBeInTheDocument();
    });

    it("halaman status pesanan punya toggle tema", () => {
        render(
            <ThemeSwitcherProvider>
                <DineOrderStatus
                    order={{
                        id: 7,
                        access_token: "token-order",
                        status: "submitted",
                        subtotal: 13000,
                        notes: null,
                        items: [],
                    }}
                    table={{ id: 1, token: "token-meja", name: "SMB-002" }}
                    storeName="D'Celup Chicken Crispy"
                />
            </ThemeSwitcherProvider>
        );

        expect(screen.getByTitle("nav.themeToDark")).toBeInTheDocument();
    });
});
