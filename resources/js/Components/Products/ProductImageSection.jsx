import { IconPhoto } from "@tabler/icons-react";
import Field from "@/Components/UI/Field";
import Input from "@/Components/UI/Input";

export default function ProductImageSection({ imagePreview, label, error, onChange }) {
    return (
        <div className="w-full bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 p-5">
            <h3 className="text-sm font-semibold text-slate-700 dark:text-slate-300 mb-4 flex items-center gap-2">
                <IconPhoto size={18} />
                Gambar Produk
            </h3>
            <div className="flex flex-col gap-4 sm:flex-row sm:items-end">
                <div className="aspect-square w-40 shrink-0 rounded-xl bg-slate-100 dark:bg-slate-800 border-2 border-dashed border-slate-300 dark:border-slate-700 flex items-center justify-center overflow-hidden sm:w-48">
                    {imagePreview ? (
                        <img
                            src={imagePreview}
                            alt="Preview"
                            className="w-full h-full object-cover"
                        />
                    ) : (
                        <div className="text-center p-6">
                            <IconPhoto
                                size={48}
                                className="mx-auto text-slate-400 mb-2"
                            />
                            <p className="text-sm text-slate-500">
                                Belum ada gambar
                            </p>
                        </div>
                    )}
                </div>
                <div className="min-w-0 flex-1">
                    <Field label={label} error={error}>
                        <Input
                            type="file"
                            onChange={onChange}
                            accept="image/*"
                        />
                    </Field>
                </div>
            </div>
        </div>
    );
}