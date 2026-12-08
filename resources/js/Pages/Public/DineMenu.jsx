import { useState } from "react";
import { Head, router } from "@inertiajs/react";
import { IconShoppingCart, IconMinus, IconPlus } from "@tabler/icons-react";
import toast from "react-hot-toast";
import ModifierModal from "@/Components/POS/ModifierModal";
import PageHeader from "@/Components/UI/PageHeader";
import Button, { IconButton } from "@/Components/UI/Button";
import Field from "@/Components/UI/Field";
import Modal from "@/Components/UI/Modal";
import Textarea from "@/Components/UI/Textarea";
import { formatCurrency } from "@/Utils/format";
import { ThemeToggle } from "@/Components/Public/PublicControls";

export default function DineMenu({ table, categories, products, selfOrderEnabled, storeName }) {
    const [cart, setCart] = useState([]);
    const [activeCategory, setActiveCategory] = useState("all");
    const [notes, setNotes] = useState("");
    const [submitting, setSubmitting] = useState(false);
    const [modalProduct, setModalProduct] = useState(null);
    const [cartOpen, setCartOpen] = useState(false);

    const optionsFor = (product) =>
        (product?.modifier_groups || []).flatMap(
            (group) => group.modifiers ?? group.options ?? []
        );

    const lineKey = (productId, modifiers) =>
        `${productId}:${[...(modifiers || [])]
            .map((modifier) =>
                typeof modifier === "object"
                    ? `${modifier.id}x${Math.max(1, Number(modifier.qty || 1))}`
                    : `${modifier}x1`
            )
            .sort()
            .join(",")}`;

    const modifierQtyFor = (item, id) =>
        Math.max(
            1,
            Number(
                (item.modifiers || []).find((modifier) => Number(modifier.id) === Number(id))?.qty || 1
            )
        );

    const priceForLine = (item) => {
        const product = products.find((candidate) => candidate.id === item.product_id);
        if (!product) return 0;

        const delta = (item.modifier_ids || []).reduce((total, id) => {
            const option = optionsFor(product).find((candidate) => candidate.id === id);
            return total + Number(option?.price_delta || 0) * modifierQtyFor(item, id);
        }, 0);

        // Qty modifier total per baris, tidak ikut skala qty produk.
        return Number(product.sell_price) * Number(item.qty) + delta;
    };

    const addLine = (productId, modifierIds = [], note = "", modifiers = null) => {
        const normalizedModifiers =
            modifiers ?? modifierIds.map((id) => ({ id, qty: 1 }));
        setCart((current) => {
            const key = lineKey(productId, normalizedModifiers);
            const index = current.findIndex(
                (item) =>
                    lineKey(item.product_id, item.modifiers || item.modifier_ids) === key &&
                    (item.note || "") === note
            );

            if (index >= 0) {
                const next = [...current];
                next[index] = { ...next[index], qty: next[index].qty + 1 };
                return next;
            }

            return [
                ...current,
                {
                    product_id: productId,
                    qty: 1,
                    note,
                    modifier_ids: modifierIds,
                    modifiers: normalizedModifiers,
                },
            ];
        });
    };

    const addItem = (product) => {
        if (product.has_modifiers) {
            setModalProduct(product);
            return;
        }

        addLine(product.id, [], "");
    };

    const removeItem = (line) => {
        setCart((current) => {
            const key = lineKey(line.product_id, line.modifiers || line.modifier_ids);
            const index = current.findIndex(
                (item) =>
                    lineKey(item.product_id, item.modifiers || item.modifier_ids) === key &&
                    (item.note || "") === (line.note || "")
            );

            if (index < 0) return current;

            const next = [...current];

            if (next[index].qty > 1) {
                next[index] = { ...next[index], qty: next[index].qty - 1 };
            } else {
                next.splice(index, 1);
            }

            return next;
        });
    };

    const cartTotal = () => cart.reduce((total, item) => total + priceForLine(item), 0);

    const cartCount = () => cart.reduce((s, i) => s + i.qty, 0);

    const getQty = (productId) =>
        cart
            .filter((item) => item.product_id === productId)
            .reduce((total, item) => total + Number(item.qty), 0);

    const handleSubmit = (paymentOption) => {
        if (!selfOrderEnabled) {
            toast.error("Fitur pemesanan sementara nonaktif.");
            return;
        }
        if (cart.length === 0) {
            toast.error("Pilih minimal satu item.");
            return;
        }
        setSubmitting(true);
        router.post(
            route("dine-order.store", table.token),
            { items: cart, notes, payment_option: paymentOption },
            {
                onSuccess: () => setSubmitting(false),
                onError: () => {
                    toast.error("Gagal mengirim pesanan.");
                    setSubmitting(false);
                },
            }
        );
    };

    const filtered = activeCategory === "all" ? products : products.filter((p) => p.category_id === Number(activeCategory));

    return (
        <>
            <Head title={`Menu ${table.name} — ${storeName}`} />
            <div className="min-h-screen bg-slate-50 dark:bg-slate-950 text-slate-900 dark:text-slate-100 flex flex-col">
                <header className="bg-white dark:bg-slate-900 border-b border-slate-200 dark:border-slate-800 sticky top-0 z-20">
                    <div className="max-w-lg mx-auto px-4 py-3">
                        <PageHeader
                            title={storeName}
                            description={`Meja ${table.name}${table.area_name ? ` · ${table.area_name}` : ""}`}
                            actions={<ThemeToggle />}
                        />
                    </div>
                </header>

                <main className="flex-1 max-w-lg mx-auto w-full px-4 py-4 pb-28">
                    <div className="flex gap-2 overflow-x-auto pb-3 -mx-4 px-4 scrollbar-hide">
                        <Button
                            size="sm"
                            variant={activeCategory === "all" ? "primary" : "secondary"}
                            onClick={() => setActiveCategory("all")}
                            className="h-auto flex-shrink-0 rounded-full px-3 py-1.5 text-sm"
                        >
                            Semua
                        </Button>
                        {categories.map((cat) => (
                            <Button
                                key={cat.id}
                                size="sm"
                                variant={activeCategory === cat.id ? "primary" : "secondary"}
                                onClick={() => setActiveCategory(cat.id)}
                                className="h-auto flex-shrink-0 rounded-full px-3 py-1.5 text-sm"
                            >
                                {cat.name}
                            </Button>
                        ))}
                    </div>

                    <div className="grid grid-cols-2 gap-3 mt-4">
                        {filtered.map((product) => {
                            const qty = getQty(product.id);
                            return (
                                <div key={product.id} className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 overflow-hidden">
                                    {product.image ? (
                                        <img src={product.image} alt={product.title} className="w-full aspect-square object-cover" loading="lazy" />
                                    ) : (
                                        <div className="w-full aspect-square bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                                            <span className="text-slate-300 dark:text-slate-600 text-4xl font-bold">{product.title?.[0] ?? "?"}</span>
                                        </div>
                                    )}
                                    <div className="p-3">
                                        <h3 className="font-medium text-slate-800 dark:text-slate-100 text-sm line-clamp-2">{product.title}</h3>
                                        <p className="text-primary-600 dark:text-primary-400 font-semibold text-sm mt-1">{formatCurrency(product.sell_price)}</p>
                                        <div className="mt-2 flex items-center justify-between">
                                            {qty === 0 ? (
                                                <Button
                                                    size="sm"
                                                    fullWidth
                                                    onClick={() => addItem(product)}
                                                    className="h-auto py-1.5 text-xs"
                                                >
                                                    + Tambah
                                                </Button>
                                            ) : (
                                                <div className="flex items-center gap-2 w-full">
                                                    <IconButton
                                                        variant="secondary"
                                                        size="sm"
                                                        label="Kurangi"
                                                        onClick={() => removeItem(cart.find((item) => item.product_id === product.id))}
                                                        className="h-7 w-7"
                                                    >
                                                        <IconMinus size={14} />
                                                    </IconButton>
                                                    <span className="flex-1 text-center font-semibold text-sm text-slate-900 dark:text-slate-100">{qty}</span>
                                                    <IconButton
                                                        variant="primary"
                                                        size="sm"
                                                        label="Tambah"
                                                        onClick={() => addItem(product)}
                                                        className="h-7 w-7"
                                                    >
                                                        <IconPlus size={14} />
                                                    </IconButton>
                                                </div>
                                            )}
                                        </div>
                                    </div>
                                </div>
                            );
                        })}
                    </div>
                </main>

                {cart.length > 0 && (
                    <div className="fixed bottom-0 left-0 right-0 bg-white dark:bg-slate-900 border-t border-slate-200 dark:border-slate-800 shadow-lg z-30">
                        <div className="max-w-lg mx-auto px-4 py-3">
                            <Button
                                fullWidth
                                onClick={() => setCartOpen(true)}
                                className="h-auto justify-between rounded-xl px-4 py-3"
                            >
                                <div className="flex items-center gap-3">
                                    <IconShoppingCart size={20} />
                                    <span className="font-medium">{cartCount()} item</span>
                                </div>
                                <span className="font-bold">{formatCurrency(cartTotal())}</span>
                            </Button>
                        </div>
                    </div>
                )}

                <Modal
                    open={cartOpen}
                    onClose={() => setCartOpen(false)}
                    title="Pesanan Anda"
                    size="lg"
                >
                    <div className="space-y-3 max-h-64 overflow-y-auto">
                        {cart.map((item) => {
                            return (
                                <div key={`${item.product_id}-${(item.modifier_ids || []).join("-")}-${item.note || ""}`} className="flex items-start justify-between gap-3 py-2 border-b border-slate-100 dark:border-slate-800 last:border-0">
                                    <div className="min-w-0">
                                        <p className="text-sm font-medium text-slate-900 dark:text-slate-100">
                                            {products.find((p) => p.id === item.product_id)?.title}
                                        </p>
                                        {(item.modifier_ids || []).length > 0 && (
                                            <p className="text-xs text-slate-500 dark:text-slate-400">
                                                {optionsFor(products.find((p) => p.id === item.product_id))
                                                    .filter((option) => item.modifier_ids.includes(option.id))
                                                    .map(
                                                        (option) =>
                                                            `${option.name}${modifierQtyFor(item, option.id) > 1 ? ` x${modifierQtyFor(item, option.id)}` : ""}`
                                                    )
                                                    .join(", ")}
                                            </p>
                                        )}
                                        {item.note && (
                                            <p className="text-xs italic text-slate-500 dark:text-slate-400">
                                                Catatan: {item.note}
                                            </p>
                                        )}
                                        <p className="text-xs text-slate-500 dark:text-slate-400">
                                            Rp{new Intl.NumberFormat("id-ID").format(products.find((p) => p.id === item.product_id)?.sell_price || 0)} × {item.qty} = {formatCurrency(priceForLine(item))}
                                        </p>
                                    </div>
                                    <div className="flex items-center gap-2">
                                        <IconButton
                                            variant="secondary"
                                            size="sm"
                                            label="Kurangi"
                                            onClick={() => removeItem(item)}
                                            className="h-7 w-7"
                                        >
                                            −
                                        </IconButton>
                                        <span className="text-sm font-medium w-5 text-center text-slate-900 dark:text-slate-100">
                                            {item.qty}
                                        </span>
                                        <IconButton
                                            variant="secondary"
                                            size="sm"
                                            label="Tambah"
                                            onClick={() =>
                                                addLine(
                                                    item.product_id,
                                                    item.modifier_ids || [],
                                                    item.note || "",
                                                    item.modifiers || null
                                                )
                                            }
                                            className="h-7 w-7"
                                        >
                                            +
                                        </IconButton>
                                    </div>
                                </div>
                            );
                        })}
                    </div>

                    <div className="mt-4 pt-3 border-t border-slate-200 dark:border-slate-800">
                        <Field label="Catatan Pesanan">
                            <Textarea
                                placeholder="Catatan pesanan (opsional)"
                                value={notes}
                                onChange={(e) => setNotes(e.target.value)}
                                rows={2}
                            />
                        </Field>
                    </div>

                    <div className="mt-4 flex flex-col gap-2">
                        <div className="flex justify-between font-semibold text-slate-900 dark:text-slate-100">
                            <span>Total</span>
                            <span>{formatCurrency(cartTotal())}</span>
                        </div>
                        <Button
                            fullWidth
                            onClick={() => {
                                setCartOpen(false);
                                handleSubmit("pay_at_counter");
                            }}
                            disabled={submitting}
                        >
                            {submitting ? "Mengirim..." : "Pesan — Bayar di Kasir"}
                        </Button>
                    </div>
                </Modal>

                <ModifierModal
                    show={Boolean(modalProduct)}
                    product={modalProduct}
                    unit={null}
                    onClose={() => setModalProduct(null)}
                    onConfirm={({ product, modifierIds, modifiers, note }) => {
                        addLine(product.id, modifierIds, note || "", modifiers);
                        setModalProduct(null);
                    }}
                />
            </div>
        </>
    );
}