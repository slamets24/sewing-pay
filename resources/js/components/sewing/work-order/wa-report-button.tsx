import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuSub,
    DropdownMenuSubContent,
    DropdownMenuSubTrigger,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { copyText, whatsappShareUrl } from '@/domain/work-order/wa-report';
import { Copy, MessageCircle, Send, Tag } from 'lucide-react';
import { toast } from 'sonner';

/** One brand's own report, for its own WhatsApp group. */
export type BrandReport = { brand: string; text: string };

type WaReportButtonProps = {
    /** Teks laporan yang disalin / dikirim (semua brand, sudah dipisah per brand). */
    text: string;
    /** Laporan per brand; muncul sebagai pilihan tambahan kalau ada lebih dari satu brand. */
    brands?: BrandReport[];
    label?: string;
    disabled?: boolean;
    size?: 'default' | 'lg';
};

/** Laporan WO ke grup WhatsApp: salin teks atau buka WhatsApp dengan teks terisi — semua brand atau satu brand. */
export function WaReportButton({ text, brands = [], label = 'Laporan WA', disabled, size = 'default' }: WaReportButtonProps) {
    const copy = async (value: string, message: string) => {
        if (await copyText(value)) toast.success(message);
        else toast.error('Gagal menyalin. Coba lewat tombol Buka WhatsApp.');
    };
    const openWa = (value: string) => window.open(whatsappShareUrl(value), '_blank', 'noopener');

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button variant="outline" size={size} disabled={disabled}>
                    <MessageCircle />
                    {label}
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="w-64">
                {brands.length > 1 && <DropdownMenuLabel className="text-xs text-muted-foreground">Semua brand (dipisah per brand)</DropdownMenuLabel>}
                <DropdownMenuItem onSelect={() => copy(text, 'Teks laporan disalin. Tinggal tempel di grup WA.')}>
                    <Copy />
                    Salin teks laporan
                </DropdownMenuItem>
                <DropdownMenuItem onSelect={() => openWa(text)}>
                    <Send />
                    Buka WhatsApp (pilih grup)
                </DropdownMenuItem>

                {brands.length > 1 && (
                    <>
                        <DropdownMenuSeparator />
                        <DropdownMenuLabel className="text-xs text-muted-foreground">Satu brand saja</DropdownMenuLabel>
                        {brands.map((report) => (
                            <DropdownMenuSub key={report.brand}>
                                <DropdownMenuSubTrigger>
                                    <Tag />
                                    <span className="truncate">{report.brand}</span>
                                </DropdownMenuSubTrigger>
                                <DropdownMenuSubContent>
                                    <DropdownMenuItem onSelect={() => copy(report.text, `Laporan ${report.brand} disalin.`)}>
                                        <Copy />
                                        Salin laporan {report.brand}
                                    </DropdownMenuItem>
                                    <DropdownMenuItem onSelect={() => openWa(report.text)}>
                                        <Send />
                                        Buka WhatsApp
                                    </DropdownMenuItem>
                                </DropdownMenuSubContent>
                            </DropdownMenuSub>
                        ))}
                    </>
                )}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
