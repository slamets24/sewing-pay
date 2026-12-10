/** Shapes of the props sent by the Laravel presenters in app/Presenters and the Sewing controllers. */

export type Stage = 'other_division' | 'printing' | 'cutting' | 'waiting_vendor' | 'at_vendor' | 'ready' | 'internal_sewing' | 'makloon_sewing' | 'sewing' | 'waiting_revision' | 'done';
export type TailorType = 'internal' | 'makloon';
export type RevisionType = 'sewing' | 'material';
export type RevisionStatus = 'waiting_material' | 'material_ready' | 'in_progress' | 'done';

export type TailorRecord = {
    id: number;
    code: string | null;
    /** Kode jahit: kode pendek penjahit di lantai produksi. */
    sewing_code?: string | null;
    name: string;
    type: TailorType;
    type_label: string;
    hr_employee_id?: number | null;
    hr_employee_number?: string | null;
    gender?: string | null;
    employment_status?: string | null;
    joined_at?: string | null;
    tenure_label?: string | null;
    whatsapp_number: string | null;
    address: string | null;
    is_active: boolean;
    notes: string | null;
    holding_qty?: number;
    items_count?: number;
    revisions_count?: number;
    today_delivered_qty?: number;
    today_earnings?: number;
};

export type CatalogArticle = {
    id: number;
    name: string;
    display_name: string;
    brand_name: string | null;
    category_name: string | null;
    fabric_type?: 'polos' | 'print' | null;
    /** Proses di vendor setelah cutting (Bordir, Prisket, ...), urut pengerjaan. */
    processes?: string[];
    sewing_rate: number;
    source: 'manual' | 'packingv2' | 'sample';
};

export type ArticleAliasRecord = { alias: string; article_id: number };

export type WorkOrderSummary = {
    id: number;
    number: string;
    channel: string | null;
    category: string | null;
    ordered_at: string | null;
    due_at: string | null;
    is_opening_stock: boolean;
    from_packing?: boolean;
    /** Dinonaktifkan / dihapus di packingv2, tapi di OPSEW sudah mulai dikerjakan (jadi tidak dihapus). */
    packing_hidden?: boolean;
    /** Statusnya sudah "selesai" di packingv2, tapi di OPSEW masih ada baris yang belum selesai. */
    packing_done?: boolean;
    is_overdue: boolean;
    /** Per nama artikel (dengan brand-nya): rencana, di gudang, dan di penjahit. Untuk laporan WA. */
    article_lines?: { name: string; brand?: string | null; processes?: string[]; qty: number; warehouse_qty: number; sewing_qty: number }[];
    is_done: boolean;
    notes: string | null;
    items_count: number;
    article_names: string[];
    planned_qty: number;
    printing_qty: number;
    cutting_qty: number;
    pending_qty: number;
    available_qty: number;
    /** Di gudang, masih harus dikirim ke vendor proses (Bordir, ...). */
    vendor_waiting_qty?: number;
    /** Sedang di vendor proses, belum kembali ke gudang. */
    vendor_qty?: number;
    sewing_qty: number;
    sewing_internal_qty: number;
    sewing_makloon_qty: number;
    hold_qty: number;
    delivered_qty: number;
    /** Sewn pieces already handed over to QC. */
    qc_qty: number;
    can_delete: boolean;
};

export type WorkOrderItemRecord = {
    id: number;
    work_order_id: number;
    work_order_number: string | null;
    due_at: string | null;
    article_id: number;
    article_name: string;
    item_type: 'print' | 'polosan';
    /** Proses di vendor setelah cutting (Bordir, Prisket, ...), urut pengerjaan. */
    processes?: string[];
    is_polosan: boolean;
    color: string | null;
    size: string | null;
    barcode_value: string | null;
    sewing_rate: number;
    planned_qty: number;
    cutting_transferred_qty: number;
    min_planned_qty: number;
    printing_qty: number;
    cutting_qty: number;
    received_qty: number;
    assigned_qty: number;
    delivered_qty: number;
    /** Sewn pieces already handed over to QC. */
    qc_qty: number;
    pending_qty: number;
    available_qty: number;
    /** Gudang → cutting: hancaan yang belum keluar ke vendor / penjahit. */
    step_back_warehouse_qty?: number;
    vendor_waiting_qty?: number;
    vendor_qty?: number;
    vendor_steps?: VendorStep[];
    open_vendor_jobs?: OpenVendorJob[];
    sewing_qty: number;
    sewing_internal_qty: number;
    sewing_makloon_qty: number;
    hold_qty: number;
    stage: Stage;
    stage_label: string;
    can_delete: boolean;
    pickups?: { id: number; tailor_name: string | null; qty: number; delivered_qty: number; can_cancel: boolean }[];
};

export type CuttingReceiptRecord = {
    id: number;
    work_order_item_id: number;
    article_name: string;
    color: string | null;
    size: string | null;
    qty: number;
    transferred_at: string;
    notes: string | null;
    created_by_name: string | null;
};

export type WorkOrderDetail = WorkOrderSummary & {
    source_text: string | null;
    items: WorkOrderItemRecord[];
    cutting_receipts?: CuttingReceiptRecord[];
};

/** Satu proses vendor pada satu baris WO: menunggu dikirim, sedang di vendor, sudah kembali. */
export type VendorStep = { process: string; waiting_qty: number; at_vendor_qty: number; done_qty: number };

export type OpenVendorJob = { id: number; process: string; vendor_name: string; qty: number; open_qty: number; sent_at: string };

export type VendorJobRecord = {
    id: number;
    work_order_item_id: number;
    article_name: string;
    color: string | null;
    size: string | null;
    process: string;
    vendor_name: string;
    qty: number;
    returned_qty: number;
    open_qty: number;
    sent_at: string;
    notes: string | null;
    created_by_name: string | null;
    can_cancel: boolean;
    returns: { id: number; qty: number; returned_at: string; created_by_name: string | null }[];
};

export type HancaanReceiptRecord = {
    id: number;
    work_order_item_id: number;
    article_name: string;
    color: string | null;
    size: string | null;
    qty: number;
    received_at: string;
    notes: string | null;
    created_by_name: string | null;
};

export type PickupItemRecord = {
    id: number;
    pickup_id: number;
    tailor_id: number;
    tailor_name: string;
    tailor_type: TailorType;
    work_order_item_id: number;
    work_order_number: string;
    due_at: string | null;
    article_name: string;
    color: string | null;
    size: string | null;
    qty: number;
    delivered_qty: number;
    remaining_qty: number;
    deliverable_qty?: number;
    open_revision_qty?: number;
    blocked_revision_qty?: number;
    in_progress_revision_qty?: number;
    sewing_rate: number;
    status: 'open' | 'done' | 'cancelled';
    status_label: string;
    picked_at: string;
    age_days: number;
    can_cancel: boolean;
};

/** One tailor and everything they are currently holding. */
export type BoardRow = {
    tailor: TailorRecord;
    remaining_qty: number;
    deliverable_qty?: number;
    items: PickupItemRecord[];
};

export type DeliveryRecord = {
    id: number;
    tailor_id: number;
    tailor_name: string;
    tailor_code: string | null;
    tailor_type: TailorType;
    work_order_item_id: number;
    work_order_number: string;
    brand_name: string | null;
    article_name: string;
    color: string | null;
    size: string | null;
    barcode_value: string | null;
    qty: number;
    sewing_rate: number;
    subtotal: number;
    is_payable: boolean;
    is_paid?: boolean;
    delivered_at: string;
    qc_shipment_id: number | null;
    qc_shipment_number: string | null;
    can_undo: boolean;
};

export type QcShipmentRecord = {
    id: number;
    number: string;
    sent_at: string;
    notes: string | null;
    qty: number;
    deliveries_count: number;
    created_by_name: string | null;
};

export type RevisionRecord = {
    id: number;
    type: RevisionType;
    type_label: string;
    status: RevisionStatus;
    status_label: string;
    next_status_label: string | null;
    found_at: 'sewing' | 'qc';
    found_at_label: string;
    work_order_number: string;
    brand_name: string | null;
    article_name: string;
    color: string | null;
    size: string | null;
    part_name: string | null;
    material_type: string | null;
    tailor_id: number;
    tailor_name: string;
    pickup_item_id: number | null;
    qty: number;
    rate: number;
    subtotal: number;
    reported_at: string;
    reported_by_name: string | null;
    completed_at: string | null;
    notes: string | null;
    is_on_slip: boolean;
    returned_to_warehouse: boolean;
    is_holding_stock: boolean;
    can_change_tailor: boolean;
};

export type RevisionPartRecord = {
    id: number;
    name: string;
    price: number;
    material_type: string;
    is_active?: boolean;
};

export type PayoutSummary = {
    id: number;
    code: string;
    /** Tanggal mulai periode; kosong untuk pencairan lama (semua sampai tanggal batas). */
    period_start?: string | null;
    cutoff_date: string;
    /** "8 – 21 Nov 2026" atau "s.d. 21 Nov 2026". */
    period_label?: string;
    status: 'draft' | 'paid';
    status_label: string;
    is_draft: boolean;
    total_tailors: number;
    total_qty: number;
    total_amount: number;
    generated_at: string | null;
    paid_at: string | null;
    notes: string | null;
    /** OPSEW tersambung ke HR: draft harus di-acc HR sebelum dibayar. */
    needs_hr_approval?: boolean;
    hr_status?: 'submitted' | 'approved' | 'returned' | null;
    hr_status_label?: string;
    hr_submitted_at?: string | null;
    hr_decided_at?: string | null;
    hr_decided_by?: string | null;
    hr_note?: string | null;
    is_locked_by_hr?: boolean;
    can_be_paid?: boolean;
    slips_count: number;
    paid_slips_count: number;
};

export type PayoutSlipLineRecord = {
    id: number;
    type: 'sewing' | 'revision' | 'meal_allowance';
    type_label: string;
    description: string;
    color: string | null;
    size: string | null;
    qty: number;
    rate: number;
    subtotal: number;
    occurred_at: string;
};

export type PayoutSlipRecord = {
    id: number;
    invoice_number: string;
    tailor_id: number;
    tailor_name: string;
    tailor_code: string | null;
    status: 'draft' | 'paid';
    status_label: string;
    is_paid: boolean;
    qty: number;
    gross_amount: number;
    bonus_amount: number;
    deduction_amount: number;
    kasbon_warung_amount?: number;
    kasbon_mingguan_amount?: number;
    /** Pencairan sedang/sudah di-acc HR: bonus/kasbon/potongan diubah di HR. */
    is_locked?: boolean;
    /** Boleh ditandai dibayar (HR sudah acc, atau OPSEW tidak memakai acc HR). */
    can_pay?: boolean;
    net_amount: number;
    notes: string | null;
    paid_at: string | null;
    whatsapp_url: string | null;
    public_url: string;
    lines: PayoutSlipLineRecord[];
};

export type PriceBenchmarkRow = {
    role?: 'tercepat' | 'sedang' | 'terlambat' | 'sampel' | 'tengah';
    color: string;
    minutes_label: string;
    price: number;
    tailor_label: string;
};

export type PriceBenchmarkSample = {
    id: number;
    color: string;
    tailor_id: number;
    tailor_name: string;
    working_hours?: number;
    meal_allowance?: number;
    started_at: string;
    finished_at: string;
    minutes_label: string;
    /** Sample per hari: jumlah pcs selesai (harga = standar harian ÷ pcs). Kosong untuk sample lama per menit. */
    pieces?: number | null;
    /** Jadwal kerja penjahit belum selesai: harga belum pasti dan belum masuk hitungan. */
    awaiting?: boolean;
    price: number;
};

/** Pilihan jam kerja + standar harian (menu Pengaturan). */
export type WorkHoursSetting = { options: Array<{ hours: number; daily_rate: number }>; default_hours: number };

/** Snapshot of the sample-based rate. Official sewing_rate stays separate until someone adopts it. */
export type PriceBenchmark = {
    hourly_rate: number;
    ready: boolean;
    color_count: number;
    needed: number;
    /** Aturan hitung dari menu Pengaturan saat patokan dihitung (snapshot lama mungkin belum punya). */
    method?: 'three_points' | 'average' | 'median';
    method_label?: string;
    rounding?: number;
    adjustment_percent?: number;
    adjusted_average?: number | null;
    raw_average: number | null;
    suggested_rate: number | null;
    points: PriceBenchmarkRow[];
    others: PriceBenchmarkRow[];
    samples: PriceBenchmarkSample[];
    calculated_at: string | null;
};

export type ArticleRecord = {
    id: number;
    source: 'manual' | 'packingv2' | 'sample';
    source_label: string;
    name: string;
    display_name: string;
    brand_name: string | null;
    category_name: string | null;
    fabric_type?: 'polos' | 'print' | null;
    processes?: string[];
    sewing_rate: number;
    makloon_sewing_rate: number | null;
    is_active: boolean;
    notes: string | null;
    variants_count: number;
    barcode_count: number;
    synced_at: string | null;
    colors: string[];
    benchmark: PriceBenchmark | null;
};

export type ManagedUserRecord = {
    id: number;
    name: string;
    email: string;
    role: string;
    role_label: string;
    is_current_user: boolean;
    can_manage: boolean;
    can_change_role: boolean;
};

export type SelectOption = { value: string; label: string };

/** Ambilan / sisa di tangan makloon per WO + artikel + warna/ukuran. */
export type MakloonPieceRow = {
    wo_number: string | null;
    article: string;
    color: string | null;
    size: string | null;
    qty: number;
    /** Tanggal ambil paling awal (YYYY-MM-DD). */
    since: string | null;
};

/** Satu slip di pencairan makloon berkala (MakloonPayoutPresenter::slip). */
export type MakloonSlipRecord = {
    id: number;
    code: string;
    status: 'draft' | 'paid';
    is_paid: boolean;
    paid_at: string | null;
    tailor: { id: number; name: string; code: string | null; whatsapp_number: string | null };
    delivered_qty: number;
    picked_qty: number;
    holding_qty: number;
    gross_amount: number;
    adjustment_amount: number;
    net_amount: number;
    payment_method: string | null;
    notes: string | null;
    lines: {
        id: number;
        wo_number: string | null;
        article: string;
        color: string | null;
        size: string | null;
        qty: number;
        rate: number;
        subtotal: number;
        delivered_at: string;
    }[];
    picked: MakloonPieceRow[];
    holding: MakloonPieceRow[];
};
