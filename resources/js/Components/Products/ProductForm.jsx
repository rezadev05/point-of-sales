import { useEffect, useState } from "react";
import { useForm, usePage, Link } from "@inertiajs/react";
import Button, { buttonStyles } from "@/Components/UI/Button";
import ProductBasicInfo from "@/Components/Products/ProductBasicInfo";
import ProductComponentsSection from "@/Components/Products/ProductComponentsSection";
import ProductImageSection from "@/Components/Products/ProductImageSection";
import ProductModifiersSection from "@/Components/Products/ProductModifiersSection";
import ProductPricingSection from "@/Components/Products/ProductPricingSection";
import ProductUnitsSection from "@/Components/Products/ProductUnitsSection";
import { getProductImageUrl } from "@/Utils/imageUrl";
import {
    formatConversionFactor,
    parseConversionFactor,
} from "@/Utils/format";
import toast from "react-hot-toast";
import { IconDeviceFloppy } from "@tabler/icons-react";
import { useTranslation } from "react-i18next";

export default function ProductForm({
    mode = "create",
    categories,
    product,
    products = [],
    units = [],
    modifierGroups = [],
    productModifierGroups = [],
    productModifierOverrides = {},
    defaultTaxRate = 11,
}) {
    const { t } = useTranslation();
    const isEdit = mode === "edit";
    const { errors } = usePage().props;
    const productCategoryId = product?.category_id;

    const initialData = isEdit
        ? {
              image: "",
              barcode: product.barcode,
              sku: product.sku,
              title: product.title,
              category_id: product.category_id,
              description: product.description,
              buy_price: product.buy_price,
              sell_price: product.sell_price,
              min_stock: product.min_stock ?? "",
              max_stock: product.max_stock ?? "",
              tax_type: product.tax_type ?? "exclusive",
              tax_rate: product.tax_rate ?? "11",
              is_composite: product.is_composite ?? false,
              components: (product.components ?? []).map((c) => ({
                  component_product_id: c.id,
                  // Pivot qty tersimpan sebagai decimal(15,4) sehingga
                  // nilainya bisa "1.0000"; normalisasi ke bilangan bulat
                  // supaya tidak gagal validasi integer saat simpan.
                  qty: Math.trunc(Number(c.pivot?.qty)) || 1,
              })),
              units: (product.units ?? []).map((u) => ({
                  unit_id: u.id,
                  is_base: !!u.pivot?.is_base,
                  // Tersimpan decimal(15,4) ("1.0000"); tampilkan bersih
                  // "1" / "1,5" di kolom input, nilai tidak berubah.
                  conversion_factor: formatConversionFactor(
                      u.pivot?.conversion_factor ?? 1
                  ),
                  sell_price: u.pivot?.sell_price ?? "",
                  barcode: u.pivot?.barcode ?? "",
              })),
              _method: "PUT",
              track_stock: product.track_stock ?? true,
              modifier_groups: productModifierGroups || [],
              modifier_overrides: productModifierOverrides || {},
          }
        : {
              image: "",
              barcode: "",
              sku: "",
              title: "",
              category_id: "",
              description: "",
              buy_price: "",
              sell_price: "",
              stock: "",
              min_stock: "",
              max_stock: "",
              tax_type: "exclusive",
              // Tarif awal dari Pengaturan Toko (data toko), tetap
              // bisa diubah per produk sebelum simpan.
              tax_rate: String(defaultTaxRate ?? 11),
              is_composite: false,
              components: [],
              units: [],
              track_stock: true,
              modifier_groups: [],
              modifier_overrides: {},
          };

    const { data, setData, post, processing, transform } = useForm(initialData);

    const [selectedCategory, setSelectedCategory] = useState(() =>
        isEdit && productCategoryId
            ? categories.find((cat) => cat.id === productCategoryId) ?? null
            : null
    );
    const [imagePreview, setImagePreview] = useState(() =>
        isEdit && product?.image ? getProductImageUrl(product.image) : null
    );

    useEffect(() => {
        if (productCategoryId) {
            setSelectedCategory(
                categories.find((cat) => cat.id === productCategoryId)
            );
        }
    }, [productCategoryId, categories]);

    const setSelectedCategoryHandler = (value) => {
        setSelectedCategory(value);
        setData("category_id", value?.id || "");
    };

    const handleImageChange = (e) => {
        const file = e.target.files[0];
        if (file) {
            setData("image", file);
            setImagePreview(URL.createObjectURL(file));
        }
    };

    const submit = (e) => {
        e.preventDefault();

        // Input konversi menerima koma desimal ("1,5") maupun titik
        // ("1.5"); kirim ke server sebagai angka agar validasi numeric
        // dan nilai tersimpan tidak berubah.
        const normalizeUnits = (current) => ({
            ...current,
            units: (current.units ?? []).map((row) => ({
                ...row,
                conversion_factor: parseConversionFactor(
                    row.conversion_factor
                ),
            })),
        });

        if (isEdit) {
            if (data.is_composite) {
                setData("sell_price", 0);
            }
            transform(normalizeUnits);
            post(route("products.update", product.id), {
                onSuccess: () => toast.success("Produk berhasil diperbarui"),
                onError: () => toast.error("Gagal memperbarui produk"),
            });
            return;
        }

        transform((current) => ({
            ...normalizeUnits(current),
            sell_price: current.is_composite ? 0 : current.sell_price,
            stock: current.is_composite ? 0 : current.stock,
        }));

        post(route("products.store"), {
            onSuccess: () => toast.success("Produk berhasil ditambahkan."),
            onError: () => toast.error("Gagal menambahkan produk."),
        });
    };

    return (
        <form onSubmit={submit}>
            <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
                <div className="lg:col-span-1">
                    <ProductImageSection
                        imagePreview={imagePreview}
                        label={
                            isEdit ? "Ganti Gambar" : "Upload Gambar (opsional)"
                        }
                        error={errors.image}
                        onChange={handleImageChange}
                    />
                </div>

                <div className="lg:col-span-2 space-y-6">
                    <ProductBasicInfo
                        categories={categories}
                        data={data}
                        setData={setData}
                        errors={errors}
                        selectedCategory={selectedCategory}
                        onCategoryChange={setSelectedCategoryHandler}
                        isEdit={isEdit}
                    />

                    {isEdit ? (
                        <>
                            {!data.is_composite && (
                                <ProductUnitsSection
                                    data={data}
                                    setData={setData}
                                    units={units}
                                    errors={errors}
                                />
                            )}
                            <ProductPricingSection
                                data={data}
                                setData={setData}
                                errors={errors}
                                product={product}
                                isEdit
                            >
                                {data.is_composite && (
                                    <ProductComponentsSection
                                        data={data}
                                        setData={setData}
                                        products={products}
                                        errors={errors}
                                        product={product}
                                        embedded
                                    />
                                )}
                            </ProductPricingSection>
                            <ProductModifiersSection
                                modifierGroups={modifierGroups}
                                data={data}
                                setData={setData}
                                errors={errors}
                            />
                        </>
                    ) : (
                        <>
                            <ProductPricingSection
                                data={data}
                                setData={setData}
                                errors={errors}
                            />
                            <ProductModifiersSection
                                modifierGroups={modifierGroups}
                                data={data}
                                setData={setData}
                                errors={errors}
                            />
                            {!data.is_composite && (
                                <ProductUnitsSection
                                    data={data}
                                    setData={setData}
                                    units={units}
                                    errors={errors}
                                />
                            )}
                            {data.is_composite && (
                                <ProductComponentsSection
                                    data={data}
                                    setData={setData}
                                    products={products}
                                    errors={errors}
                                />
                            )}
                        </>
                    )}

                    <div className="flex justify-end gap-3">
                        <Link
                            href={route("products.index")}
                            className={buttonStyles({ variant: "secondary" })}
                        >
                            {t("common.buttons.cancel")}
                        </Link>
                        <Button type="submit" disabled={processing}>
                            <IconDeviceFloppy size={18} />
                            {processing
                                ? t("common.buttons.saving")
                                : isEdit
                                  ? t("common.buttons.saveChanges")
                                  : "Simpan Produk"}
                        </Button>
                    </div>
                </div>
            </div>
        </form>
    );
}