import toast from "react-hot-toast";

/**
 * Unduh file export (mis. .xlsx) dari URL GET dan picu unduhan browser.
 * Nama file diambil dari header Content-Disposition bila ada, kalau tidak
 * pakai fallback. Mengembalikan true bila unduhan dimulai, false bila gagal.
 */
export async function downloadExport(url, fallbackFilename = "export.xlsx") {
    let response;
    try {
        response = await fetch(url, {
            credentials: "same-origin",
            headers: { Accept: "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" },
        });
    } catch (error) {
        toast.error("Export gagal: tidak dapat terhubung ke server.");
        return false;
    }

    if (!response.ok) {
        toast.error(
            response.status === 403
                ? "Anda tidak punya izin untuk export laporan ini."
                : "Export gagal, coba lagi."
        );
        return false;
    }

    const disposition = response.headers.get("Content-Disposition") ?? "";
    const filenameMatch = /filename\*?=(?:UTF-8''|")?([^";]+)"?/i.exec(disposition);
    const filename = (filenameMatch?.[1] ?? fallbackFilename).replace(/^["']|["']$/g, "");

    const blob = await response.blob();
    const blobUrl = URL.createObjectURL(blob);
    const anchor = document.createElement("a");
    anchor.href = blobUrl;
    anchor.download = filename;
    document.body.appendChild(anchor);
    anchor.click();
    anchor.remove();
    URL.revokeObjectURL(blobUrl);

    return true;
}
