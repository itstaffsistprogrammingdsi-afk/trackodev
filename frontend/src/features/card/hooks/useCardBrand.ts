import { useCallback, useEffect, useState } from "react";
import api from "@/lib/axios";
import { Brand, Card } from "../types";
import { useRealtimeRevision } from "@/hooks/useRealtimeRevision";
import { deleteBrand as deleteBrandRequest } from "../api/card.api";
import { trackCardSave } from "../state/cardSaveStatus";
import { translate } from "@/i18n/translate";

interface UseCardBrandReturn {
  brands: Brand[];
  loading: boolean;

  attachBrand: (brandId: string) => Promise<void>;
  detachBrand: (brandId: string) => Promise<void>;
  createAndAttach: (name: string, color: string) => Promise<void>;
  removeBrand: (brandId: string) => Promise<void>;
  error: string | null;
}

const brandNameCollator = new Intl.Collator("id", {
  sensitivity: "base",
  numeric: true,
});

function sortBrands(brands: Brand[]): Brand[] {
  return [...brands].sort((left, right) => {
    const nameOrder = brandNameCollator.compare(left.name, right.name);

    return nameOrder || left.id.localeCompare(right.id);
  });
}

export function useCardBrand(
  card: Card | null,
  isOpen: boolean,
  setDetail?: React.Dispatch<React.SetStateAction<Card | null>>
): UseCardBrandReturn {
  const realtimeRevision = useRealtimeRevision(["ActivityLog", "Brand"]);
  const [brands, setBrands] = useState<Brand[]>([]);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const campaignId = card?.campaign_id
    ?? card?.campaign?.id
    ?? card?.board?.campaign_id;

  // =========================================
  // FETCH ALL BRANDS
  // =========================================
  const fetchBrands = useCallback(async () => {
    try {
      setLoading(true);
      // brand.view adalah akses read-only ke katalog. Jangan menyaring katalog
      // berdasarkan card di sini karena brand dari campaign lain tetap perlu
      // terlihat; BrandSection yang menentukan mana yang dapat di-attach.
      const res = await api.get("/brands");
      setBrands(sortBrands(res.data?.data ?? res.data ?? []));
      setError(null);
    } catch (err) {
      console.error(err);
      setError(translate("Gagal memuat daftar brand.", "Failed to load brands."));
    } finally {
      setLoading(false);
    }
  }, []);

  // =========================================
  // CREATE + ATTACH
  // =========================================
  const createAndAttach = async (name: string, color: string) => {
    if (!card) return;

    if (!campaignId) {
      const campaignError = new Error(
        translate("Campaign card tidak ditemukan.", "Card campaign not found."),
      );
      setError(campaignError.message);
      throw campaignError;
    }

    setError(null);

    try {
      const res = await api.post("/brands", {
        name: name.trim(),
        color,
        campaign_id: campaignId,
      });

      const newBrand: Brand = res.data.data ?? res.data;

      await trackCardSave(
        card.id,
        () => api.post(`/cards/${card.id}/brands/${newBrand.id}/attach`),
        translate(
          "Brand gagal dipasang ke card.",
          "Failed to attach the brand to the card.",
        ),
      );

      setBrands((prev) => sortBrands([
        ...prev.filter((brand) => brand.id !== newBrand.id),
        { ...newBrand, cards_count: (newBrand.cards_count ?? 0) + 1 },
      ]));

      // 🔥 IMPORTANT: sync ke detail state
      setDetail?.((prev) => {
        if (!prev) return prev;

        const exists = prev.brands?.some((b) => b.id === newBrand.id);

        return {
          ...prev,
          brands: exists
            ? prev.brands!
            : sortBrands([...(prev.brands || []), newBrand]),
        };
      });
    } catch (err) {
      console.error(err);
      setError(errorMessage(err, translate("Brand gagal dibuat.", "Failed to create brand.")));
      throw err;
    }
  };

  // =========================================
  // ATTACH EXISTING
  // =========================================
  const attachBrand = async (brandId: string) => {
    if (!card) return;

    setError(null);

    try {
      await trackCardSave(
        card.id,
        () => api.post(`/cards/${card.id}/brands/${brandId}/attach`),
        translate("Brand gagal ditambahkan.", "Failed to attach the brand."),
      );

      const brand = brands.find((b) => b.id === brandId);
      if (!brand) return;

      setDetail?.((prev) => {
        if (!prev) return prev;

        const exists = prev.brands?.some((b) => b.id === brandId);

        return {
          ...prev,
          brands: exists
            ? prev.brands!
            : sortBrands([...(prev.brands || []), brand]),
        };
      });
      setBrands((prev) => prev.map((brand) =>
        brand.id === brandId
          ? { ...brand, cards_count: (brand.cards_count ?? 0) + 1 }
          : brand
      ));
    } catch (err) {
      console.error(err);
      setError(errorMessage(err, translate("Brand gagal ditambahkan.", "Failed to attach brand.")));
    }
  };

  // =========================================
  // DETACH
  // =========================================
  const detachBrand = async (brandId: string) => {
    if (!card) return;

    setError(null);

    try {
      await trackCardSave(
        card.id,
        () => api.delete(`/cards/${card.id}/brands/${brandId}/detach`),
        translate("Brand gagal dilepas.", "Failed to detach the brand."),
      );

      setDetail?.((prev) => {
        if (!prev) return prev;

        return {
          ...prev,
          brands: (prev.brands || []).filter((b) => b.id !== brandId),
        };
      });
      setBrands((prev) => prev.map((brand) =>
        brand.id === brandId
          ? { ...brand, cards_count: Math.max(0, (brand.cards_count ?? 0) - 1) }
          : brand
      ));
    } catch (err) {
      console.error(err);
      setError(errorMessage(err, translate("Brand gagal dilepas.", "Failed to detach brand.")));
    }
  };

  // Konfirmasi hapus dilakukan di UI (konfirmasi inline dua langkah),
  // hook ini hanya mengeksekusi penghapusan.
  const removeBrand = async (brandId: string) => {
    setError(null);

    try {
      await deleteBrandRequest(brandId);
      setBrands((prev) => prev.filter((brand) => brand.id !== brandId));
    } catch (err) {
      console.error(err);
      setError(errorMessage(err, translate("Brand gagal dihapus.", "Failed to delete brand.")));
    }
  };

  // =========================================
  // INIT
  // =========================================
  useEffect(() => {
    if (isOpen) fetchBrands();
  }, [isOpen, fetchBrands, realtimeRevision]);

  return {
    brands,
    loading,
    attachBrand,
    detachBrand,
    createAndAttach,
    removeBrand,
    error,
  };
}

function errorMessage(err: unknown, fallback: string): string {
  const response = (err as {
    response?: {
      data?: {
        message?: string;
        errors?: Record<string, string[]>;
      };
    };
  }).response;
  const validationMessage = response?.data?.errors?.name?.[0];

  return validationMessage || response?.data?.message || fallback;
}
