'use client';

import React, { useEffect, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
  CreditCard,
  Nfc,
  Plus,
  CheckCircle2,
  XCircle,
  Clock,
  ShieldAlert,
  ShieldCheck,
  Wallet,
  Building2,
  UserCheck,
  Receipt,
  Loader2,
  AlertTriangle,
  FileUp,
  Eye,
  Smartphone,
  ArrowRight,
  RefreshCw,
} from 'lucide-react';

import { Card, CardContent, CardHeader, CardTitle, CardDescription } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { Input, Textarea } from '@/components/ui/input';
import { Select } from '@/components/ui/select';
import { Modal } from '@/components/ui/modal';
import {
  TableShell,
  Table,
  TableHead,
  TableBody,
  TableRow,
  TableHeaderCell,
  TableCell,
} from '@/components/ui/table';
import { useToast } from '@/components/ui/toast';
import { apiFetch } from '@/lib/apiFetch';
import {
  BANK_LABELS,
  cancelEmoneyScan,
  checkNfcStatus,
  isNativeNfcAvailable,
  scanEmoneyCard,
  type EmoneyIssuerBank,
  type NfcHardwareStatus,
} from '@/lib/emoney/nfcBridge';

function formatIdr(value?: number | null): string {
  const num = Number(value ?? 0);
  return `Rp ${num.toLocaleString('id-ID')}`;
}

const CLAIM_STATUS_META: Record<
  string,
  { label: string; variant: 'neutral' | 'warning' | 'info' | 'success' | 'danger' }
> = {
  draft: { label: 'Draft', variant: 'neutral' },
  submitted: { label: 'Menunggu Atasan', variant: 'warning' },
  manager_approved: { label: 'Menunggu Finance', variant: 'info' },
  finance_approved: { label: 'Disetujui Finance', variant: 'info' },
  paid: { label: 'Paid (Reimbursed)', variant: 'success' },
  settled: { label: 'Settled (Ops Card)', variant: 'success' },
  rejected: { label: 'Ditolak', variant: 'danger' },
};

const OPERATIONAL_PURPOSES = [
  'Antar Dokumen / Kontrak',
  'Event / Pameran / Seminar',
  'Rapat Eksternal / Partner',
  'Survey Lapangan / Instalasi',
  'Operasional Kantor Umum',
];

export default function EmoneyExpensesPage() {
  const qc = useQueryClient();
  const toast = useToast();

  const [activeTab, setActiveTab] = useState<'mine' | 'manager_queue' | 'finance_queue' | 'cards'>('mine');
  const [statusFilter, setStatusFilter] = useState('all');
  const [categoryFilter, setCategoryFilter] = useState('all');

  // Native NFC hardware status
  const [nfcStatus, setNfcStatus] = useState<NfcHardwareStatus>({
    available: false,
    supported: false,
    enabled: false,
    platform: 'web',
  });

  useEffect(() => {
    checkNfcStatus().then(setNfcStatus);
  }, []);

  // Modals
  const [showTapModal, setShowTapModal] = useState(false);
  const [isScanningNfc, setIsScanningNfc] = useState(false);
  const [tapContext, setTapContext] = useState<'standalone_check' | 'trip_start' | 'clock_in' | 'clock_out' | 'topup_verify'>('standalone_check');
  const [tapOwnership, setTapOwnership] = useState<'personal' | 'company_operational'>('personal');
  const [tapResult, setTapResult] = useState<any | null>(null);
  const [diagnosticMode, setDiagnosticMode] = useState(false);

  // Manual tap sync (fallback for web/testing)
  const [manualTapBank, setManualTapBank] = useState<EmoneyIssuerBank>('mandiri');
  const [manualTapCardNumber, setManualTapCardNumber] = useState('');
  const [manualTapBalance, setManualTapBalance] = useState('');

  // Card Registration Modal
  const [showRegisterCardModal, setShowRegisterCardModal] = useState(false);
  const [cardForm, setCardForm] = useState({
    label: '',
    issuer_bank: 'mandiri' as EmoneyIssuerBank,
    ownership_type: 'personal' as 'personal' | 'company_operational',
    card_number: '',
    last_known_balance: '',
    low_balance_threshold: '100000',
  });

  // Card Detail / Transactions Modal
  const [selectedCardId, setSelectedCardId] = useState<number | null>(null);
  const [selectedTxIds, setSelectedTxIds] = useState<number[]>([]);

  // Create Claim Modal
  const [showCreateClaimModal, setShowCreateClaimModal] = useState(false);
  const [claimMode, setClaimMode] = useState<'nfc_tx' | 'nfc_delta' | 'manual'>('manual');
  const [claimForm, setClaimForm] = useState({
    title: '',
    category: 'sales_visit' as 'sales_visit' | 'daily_operational',
    claim_type: '' as '' | 'reimbursement' | 'company_card_settlement',
    operational_purpose: 'Antar Dokumen / Kontrak',
    lead_id: '',
    emoney_card_id: '',
    start_tap_log_id: '',
    end_tap_log_id: '',
    notes: '',
    submit_now: true,
    receipt_file: null as File | null,
  });
  const [manualItems, setManualItems] = useState<
    Array<{ expense_type: string; description: string; amount_idr: string }>
  >([{ expense_type: 'toll', description: '', amount_idr: '' }]);

  // Claim Detail & Approval Modal
  const [selectedClaimId, setSelectedClaimId] = useState<number | null>(null);
  const [approvalNote, setApprovalNote] = useState('');
  const [rejectReason, setRejectReason] = useState('');
  const [showRejectInput, setShowRejectInput] = useState(false);

  // ── Queries ──
  const { data: overviewRes } = useQuery({
    queryKey: ['emoney-overview'],
    queryFn: () => apiFetch('/emoney/overview').then((r) => r.json()),
  });
  const overview = overviewRes?.data ?? {};

  const { data: cardsRes, isLoading: cardsLoading } = useQuery({
    queryKey: ['emoney-cards'],
    queryFn: () => apiFetch('/emoney/cards').then((r) => r.json()),
  });
  const cardsList: any[] = cardsRes?.data ?? [];

  const { data: claimsRes, isLoading: claimsLoading } = useQuery({
    queryKey: ['emoney-claims', activeTab, statusFilter, categoryFilter],
    enabled: activeTab !== 'cards',
    queryFn: () => {
      const params = new URLSearchParams({
        scope: activeTab,
        status: statusFilter,
        category: categoryFilter,
      });
      return apiFetch(`/emoney/claims?${params.toString()}`).then((r) => r.json());
    },
  });
  const claimsList: any[] = claimsRes?.data ?? [];

  const { data: leadsRes } = useQuery({
    queryKey: ['leads-dropdown-emoney'],
    enabled: showCreateClaimModal,
    queryFn: () => apiFetch('/leads?per_page=100').then((r) => r.json()),
  });
  const leadsList: any[] = leadsRes?.data ?? [];

  const { data: cardTxRes, isLoading: cardTxLoading } = useQuery({
    queryKey: ['emoney-card-transactions', selectedCardId],
    enabled: Boolean(selectedCardId),
    queryFn: () => apiFetch(`/emoney/cards/${selectedCardId}/transactions`).then((r) => r.json()),
  });
  const cardDetail = cardTxRes?.data;

  const { data: claimDetailRes, isLoading: claimDetailLoading } = useQuery({
    queryKey: ['emoney-claim-detail', selectedClaimId],
    enabled: Boolean(selectedClaimId),
    queryFn: () => apiFetch(`/emoney/claims/${selectedClaimId}`).then((r) => r.json()),
  });
  const claimDetail = claimDetailRes?.data;

  const refreshAll = () => {
    qc.invalidateQueries({ queryKey: ['emoney-overview'] });
    qc.invalidateQueries({ queryKey: ['emoney-cards'] });
    qc.invalidateQueries({ queryKey: ['emoney-claims'] });
    if (selectedCardId) qc.invalidateQueries({ queryKey: ['emoney-card-transactions', selectedCardId] });
    if (selectedClaimId) qc.invalidateQueries({ queryKey: ['emoney-claim-detail', selectedClaimId] });
  };

  // ── Mutations ──
  const tapMutation = useMutation({
    mutationFn: async (payload: any) => {
      const res = await apiFetch('/emoney/tap', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload),
      });
      const json = await res.json().catch(() => ({}));
      if (!res.ok) throw new Error(json.message || 'Gagal mencatat tap e-Money.');
      return json.data;
    },
    onSuccess: (data) => {
      setTapResult(data);
      refreshAll();
      toast.success(
        'Kartu e-Money Terbaca',
        `${BANK_LABELS[data.card.issuer_bank] ?? data.card.issuer_bank} · Saldo ${formatIdr(data.card.last_known_balance)}`
      );
    },
    onError: (err: any) => {
      toast.error('Gagal Mencatat Tap', err.message);
    },
  });

  const registerCardMutation = useMutation({
    mutationFn: async () => {
      const res = await apiFetch('/emoney/cards', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          label: cardForm.label.trim(),
          issuer_bank: cardForm.issuer_bank,
          ownership_type: cardForm.ownership_type,
          card_number: cardForm.card_number.trim(),
          last_known_balance: Number(cardForm.last_known_balance || 0),
          low_balance_threshold: Number(cardForm.low_balance_threshold || 100000),
        }),
      });
      const json = await res.json().catch(() => ({}));
      if (!res.ok) throw new Error(json.message || 'Gagal mendaftarkan kartu.');
      return json.data;
    },
    onSuccess: () => {
      refreshAll();
      setShowRegisterCardModal(false);
      setCardForm({
        label: '',
        issuer_bank: 'mandiri',
        ownership_type: 'personal',
        card_number: '',
        last_known_balance: '',
        low_balance_threshold: '100000',
      });
      toast.success('Kartu e-Money berhasil didaftarkan.');
    },
    onError: (err: any) => toast.error('Gagal Daftar Kartu', err.message),
  });

  const createClaimMutation = useMutation({
    mutationFn: async () => {
      const hasFile = Boolean(claimForm.receipt_file);
      let res: Response;

      if (hasFile && claimForm.receipt_file) {
        const fd = new FormData();
        fd.append('title', claimForm.title.trim());
        fd.append('category', claimForm.category);
        if (claimForm.claim_type) fd.append('claim_type', claimForm.claim_type);
        if (claimForm.category === 'daily_operational') {
          fd.append('operational_purpose', claimForm.operational_purpose);
        }
        if (claimForm.lead_id) fd.append('lead_id', claimForm.lead_id);
        if (claimForm.emoney_card_id) fd.append('emoney_card_id', claimForm.emoney_card_id);
        if (claimForm.notes) fd.append('notes', claimForm.notes);
        fd.append('submit_now', claimForm.submit_now ? '1' : '0');
        fd.append('receipt_file', claimForm.receipt_file);

        if (claimMode === 'nfc_tx') {
          selectedTxIds.forEach((id) => fd.append('emoney_transaction_ids[]', String(id)));
        } else if (claimMode === 'nfc_delta') {
          fd.append('start_tap_log_id', claimForm.start_tap_log_id);
          fd.append('end_tap_log_id', claimForm.end_tap_log_id);
        } else {
          manualItems.forEach((item, idx) => {
            if (!item.description.trim() || !Number(item.amount_idr)) return;
            fd.append(`items[${idx}][expense_type]`, item.expense_type);
            fd.append(`items[${idx}][description]`, item.description.trim());
            fd.append(`items[${idx}][amount_idr]`, String(Number(item.amount_idr)));
          });
        }

        res = await apiFetch('/emoney/claims', { method: 'POST', body: fd });
      } else {
        const body: any = {
          title: claimForm.title.trim(),
          category: claimForm.category,
          claim_type: claimForm.claim_type || undefined,
          operational_purpose: claimForm.category === 'daily_operational' ? claimForm.operational_purpose : undefined,
          lead_id: claimForm.lead_id ? Number(claimForm.lead_id) : undefined,
          emoney_card_id: claimForm.emoney_card_id ? Number(claimForm.emoney_card_id) : undefined,
          notes: claimForm.notes || undefined,
          submit_now: claimForm.submit_now,
        };

        if (claimMode === 'nfc_tx') {
          body.emoney_transaction_ids = selectedTxIds;
        } else if (claimMode === 'nfc_delta') {
          body.start_tap_log_id = Number(claimForm.start_tap_log_id);
          body.end_tap_log_id = Number(claimForm.end_tap_log_id);
        } else {
          body.items = manualItems
            .filter((i) => i.description.trim() && Number(i.amount_idr) > 0)
            .map((i) => ({
              expense_type: i.expense_type,
              description: i.description.trim(),
              amount_idr: Number(i.amount_idr),
            }));
        }

        res = await apiFetch('/emoney/claims', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify(body),
        });
      }

      const json = await res.json().catch(() => ({}));
      if (!res.ok) throw new Error(json.message || 'Gagal membuat klaim biaya.');
      return json.data;
    },
    onSuccess: (created) => {
      refreshAll();
      setShowCreateClaimModal(false);
      setSelectedTxIds([]);
      setClaimForm({
        title: '',
        category: 'sales_visit',
        claim_type: '',
        operational_purpose: 'Antar Dokumen / Kontrak',
        lead_id: '',
        emoney_card_id: '',
        start_tap_log_id: '',
        end_tap_log_id: '',
        notes: '',
        submit_now: true,
        receipt_file: null,
      });
      setManualItems([{ expense_type: 'toll', description: '', amount_idr: '' }]);
      toast.success('Klaim Berhasil Dibuat', `${created.claim_number} · ${formatIdr(created.total_amount_idr)}`);
    },
    onError: (err: any) => toast.error('Gagal Membuat Klaim', err.message),
  });

  const actionMutation = useMutation({
    mutationFn: async ({
      claimId,
      action,
      payload,
    }: {
      claimId: number;
      action: 'submit' | 'approve-manager' | 'approve-finance' | 'settle' | 'reject';
      payload?: any;
    }) => {
      const res = await apiFetch(`/emoney/claims/${claimId}/${action}`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload ?? {}),
      });
      const json = await res.json().catch(() => ({}));
      if (!res.ok) throw new Error(json.message || 'Aksi gagal diproses.');
      return json.data;
    },
    onSuccess: (_, vars) => {
      refreshAll();
      setApprovalNote('');
      setRejectReason('');
      setShowRejectInput(false);
      const label =
        vars.action === 'approve-manager'
          ? 'Disetujui Atasan — diteruskan ke Finance.'
          : vars.action === 'approve-finance'
            ? 'Disetujui Finance.'
            : vars.action === 'settle'
              ? 'Klaim ditandai Paid / Settled.'
              : vars.action === 'reject'
                ? 'Klaim ditolak.'
                : 'Klaim diajukan.';
      toast.success('Status Diperbarui', label);
    },
    onError: (err: any) => toast.error('Gagal Memproses', err.message),
  });

  // ── Native NFC Scan Handler ──
  const handleStartNativeScan = async () => {
    setIsScanningNfc(true);
    setTapResult(null);
    try {
      const scan = await scanEmoneyCard({ timeoutMs: 25000, diagnostic: diagnosticMode });
      let lat: number | undefined;
      let lng: number | undefined;
      if (typeof navigator !== 'undefined' && navigator.geolocation) {
        await new Promise<void>((resolve) => {
          navigator.geolocation.getCurrentPosition(
            (pos) => {
              lat = Number(pos.coords.latitude.toFixed(6));
              lng = Number(pos.coords.longitude.toFixed(6));
              resolve();
            },
            () => resolve(),
            { timeout: 3000 }
          );
        });
      }

      tapMutation.mutate({
        ...scan,
        tap_context: tapContext,
        ownership_type: tapOwnership,
        lat,
        lng,
      });
    } catch (err: any) {
      toast.error('NFC Scan Gagal', err?.message || 'Tidak dapat membaca kartu e-Money.');
    } finally {
      setIsScanningNfc(false);
    }
  };

  const handleOpenClaimFromTransactions = (card: any, txIds: number[]) => {
    setSelectedCardId(null);
    setSelectedTxIds(txIds);
    setClaimMode('nfc_tx');
    setClaimForm((prev) => ({
      ...prev,
      emoney_card_id: String(card.id),
      claim_type: card.ownership_type === 'company_operational' ? 'company_card_settlement' : 'reimbursement',
      title: `Biaya e-Money (${BANK_LABELS[card.issuer_bank] ?? card.issuer_bank})`,
    }));
    setShowCreateClaimModal(true);
  };

  return (
    <div className="space-y-6 p-6">
      {/* Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <h1 className="text-2xl font-bold tracking-tight text-foreground">
            e-Money NFC &amp; Field Expenses
          </h1>
          <p className="text-sm text-muted-foreground">
            Klaim tol/parkir Sales Visit &amp; Operasional Harian, monitoring saldo kartu perusahaan, dan approval bertahap (Atasan → Finance).
          </p>
        </div>

        <div className="flex flex-wrap items-center gap-2">
          <Button
            variant="outline"
            onClick={() => {
              setTapResult(null);
              setShowTapModal(true);
            }}
          >
            <Nfc className="h-4 w-4 mr-2 text-[var(--brand)]" />
            Tap e-Money (NFC)
          </Button>
          <Button
            variant="outline"
            onClick={() => setShowRegisterCardModal(true)}
          >
            <CreditCard className="h-4 w-4 mr-2" />
            Daftar Kartu
          </Button>
          <Button
            onClick={() => {
              setClaimMode('manual');
              setSelectedTxIds([]);
              setShowCreateClaimModal(true);
            }}
          >
            <Plus className="h-4 w-4 mr-2" />
            Buat Klaim Biaya
          </Button>
        </div>
      </div>

      {/* Native NFC Bridge Status Pill */}
      <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-border bg-card px-4 py-3 text-xs">
        <div className="flex items-center gap-2.5">
          <Smartphone className="h-4 w-4 text-[var(--brand)] shrink-0" />
          <span className="font-medium text-foreground">
            {nfcStatus.available
              ? `Leadsy Mobile NFC Aktif (${nfcStatus.platform.toUpperCase()}) — Siap baca Mandiri e-Money, BCA Flazz Gen 2, BNI TapCash & BRI BRIZZI`
              : 'Mode Web Browser — Untuk scan NFC kartu e-Money langsung, buka lewat aplikasi Leadsy Mobile (Android/iOS). Klaim struk manual tetap tersedia penuh di browser.'}
          </span>
        </div>
        <Badge variant={nfcStatus.available ? 'success' : 'neutral'}>
          {nfcStatus.available ? 'NFC Hardware Ready' : 'Web Fallback Mode'}
        </Badge>
      </div>

      {/* Low-Balance Company Operational Cards Alert */}
      {Array.isArray(overview.low_balance_cards) && overview.low_balance_cards.length > 0 && (
        <div className="rounded-xl border border-[color-mix(in_oklch,var(--status-warning)_35%,transparent)] bg-[color-mix(in_oklch,var(--status-warning)_10%,transparent)] p-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
          <div className="flex items-start gap-2.5 text-xs text-foreground">
            <AlertTriangle className="h-4 w-4 shrink-0 text-[var(--status-warning)] mt-0.5" />
            <div>
              <p className="font-semibold">
                {overview.low_balance_cards.length} Kartu Operasional Perusahaan Saldo Menipis (Perlu Top-Up)
              </p>
              <p className="text-muted-foreground mt-0.5">
                {overview.low_balance_cards
                  .map((c: any) => `${c.label} (${formatIdr(c.last_known_balance)})`)
                  .join(' · ')}
              </p>
            </div>
          </div>
          <Button variant="outline" size="sm" onClick={() => setActiveTab('cards')}>
            Lihat Kartu
          </Button>
        </div>
      )}

      {/* KPI Cards */}
      <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <div className="p-4 rounded-xl border border-border bg-card flex items-center justify-between shadow-xs">
          <div>
            <div className="text-xs font-semibold text-muted-foreground uppercase tracking-wider">
              Klaim Saya Bulan Ini
            </div>
            <div className="text-xl font-bold tracking-tight text-foreground mt-0.5">
              {formatIdr(overview.my_month_total_idr)}
            </div>
            <div className="text-[11px] text-muted-foreground mt-0.5">
              {overview.my_pending_claims ?? 0} klaim sedang diproses
            </div>
          </div>
          <div className="p-2.5 rounded-lg bg-primary/10 text-primary">
            <Receipt className="h-5 w-5" />
          </div>
        </div>

        <div className="p-4 rounded-xl border border-border bg-card flex items-center justify-between shadow-xs">
          <div>
            <div className="text-xs font-semibold text-muted-foreground uppercase tracking-wider">
              Antrean Atasan / Manager
            </div>
            <div className="text-2xl font-bold tracking-tight text-[var(--status-warning)] mt-0.5">
              {overview.manager_queue_count ?? 0}
            </div>
            <div className="text-[11px] text-muted-foreground mt-0.5">Tahap 1: Persetujuan Atasan</div>
          </div>
          <div className="p-2.5 rounded-lg bg-[color-mix(in_oklch,var(--status-warning)_12%,transparent)] text-[var(--status-warning)]">
            <UserCheck className="h-5 w-5" />
          </div>
        </div>

        <div className="p-4 rounded-xl border border-border bg-card flex items-center justify-between shadow-xs">
          <div>
            <div className="text-xs font-semibold text-muted-foreground uppercase tracking-wider">
              Antrean Finance
            </div>
            <div className="text-2xl font-bold tracking-tight text-[var(--brand)] mt-0.5">
              {overview.finance_queue_count ?? 0}
            </div>
            <div className="text-[11px] text-muted-foreground mt-0.5">Tahap 2: Verifikasi &amp; Pembayaran</div>
          </div>
          <div className="p-2.5 rounded-lg bg-[color-mix(in_oklch,var(--brand)_12%,transparent)] text-[var(--brand)]">
            <Wallet className="h-5 w-5" />
          </div>
        </div>

        <div className="p-4 rounded-xl border border-border bg-card flex items-center justify-between shadow-xs">
          <div>
            <div className="text-xs font-semibold text-muted-foreground uppercase tracking-wider">
              Saldo Kartu Kantor
            </div>
            <div className="text-xl font-bold tracking-tight text-[var(--status-success)] mt-0.5">
              {formatIdr(overview.company_cards_total_balance_idr)}
            </div>
            <div className="text-[11px] text-muted-foreground mt-0.5">
              {overview.company_cards_count ?? 0} kartu operasional aktif
            </div>
          </div>
          <div className="p-2.5 rounded-lg bg-[color-mix(in_oklch,var(--status-success)_12%,transparent)] text-[var(--status-success)]">
            <Building2 className="h-5 w-5" />
          </div>
        </div>
      </div>

      {/* Tabs & Filters */}
      <div className="flex flex-col md:flex-row md:items-center justify-between gap-3">
        <div className="inline-flex flex-wrap items-center gap-1 rounded-xl border border-border bg-card p-1">
          {[
            { id: 'mine', label: 'Klaim Saya', count: overview.my_pending_claims },
            ...(overview.can_approve_manager
              ? [{ id: 'manager_queue', label: 'Approval Atasan', count: overview.manager_queue_count }]
              : []),
            ...(overview.can_approve_finance
              ? [{ id: 'finance_queue', label: 'Approval Finance', count: overview.finance_queue_count }]
              : []),
            { id: 'cards', label: 'Kartu e-Money & Tap', count: cardsList.length },
          ].map((tab) => (
            <button
              key={tab.id}
              type="button"
              onClick={() => setActiveTab(tab.id as any)}
              className={`px-3 py-1.5 rounded-lg text-xs font-medium transition-colors flex items-center gap-1.5 ${
                activeTab === tab.id
                  ? 'bg-primary text-primary-foreground shadow-xs'
                  : 'text-muted-foreground hover:text-foreground hover:bg-muted/60'
              }`}
            >
              <span>{tab.label}</span>
              {typeof tab.count === 'number' && tab.count > 0 && (
                <span
                  className={`px-1.5 py-0.2 rounded-full text-[10px] font-bold ${
                    activeTab === tab.id ? 'bg-primary-foreground/20 text-primary-foreground' : 'bg-muted text-foreground'
                  }`}
                >
                  {tab.count}
                </span>
              )}
            </button>
          ))}
        </div>

        {activeTab !== 'cards' && (
          <div className="flex items-center gap-2">
            <Select value={categoryFilter} onChange={(e) => setCategoryFilter(e.target.value)} className="w-44">
              <option value="all">Semua Kategori</option>
              <option value="sales_visit">Sales Visit</option>
              <option value="daily_operational">Operasional Harian</option>
            </Select>
            <Select value={statusFilter} onChange={(e) => setStatusFilter(e.target.value)} className="w-44">
              <option value="all">Semua Status</option>
              <option value="submitted">Menunggu Atasan</option>
              <option value="manager_approved">Menunggu Finance</option>
              <option value="finance_approved">Disetujui Finance</option>
              <option value="paid">Paid</option>
              <option value="settled">Settled</option>
              <option value="rejected">Ditolak</option>
            </Select>
          </div>
        )}
      </div>

      {/* Content Area */}
      {activeTab === 'cards' ? (
        cardsLoading ? (
          <div className="py-16 text-center text-sm text-muted-foreground">
            <Loader2 className="h-6 w-6 animate-spin mx-auto mb-2" />
            Memuat kartu e-Money...
          </div>
        ) : cardsList.length === 0 ? (
          <Card>
            <CardContent className="p-12 text-center space-y-3">
              <CreditCard className="h-10 w-10 mx-auto text-muted-foreground/40" />
              <div className="font-semibold text-foreground">Belum ada kartu e-Money terdaftar</div>
              <p className="text-xs text-muted-foreground max-w-md mx-auto">
                Tap kartu Mandiri e-Money, BCA Flazz, BNI TapCash, atau BRI BRIZZI via Leadsy Mobile NFC atau daftarkan secara manual.
              </p>
              <Button size="sm" onClick={() => setShowRegisterCardModal(true)}>
                <Plus className="h-4 w-4 mr-1.5" /> Daftarkan Kartu Pertama
              </Button>
            </CardContent>
          </Card>
        ) : (
          <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            {cardsList.map((card) => (
              <Card key={card.id} className="flex flex-col justify-between">
                <CardHeader className="pb-3">
                  <div className="flex items-start justify-between gap-2">
                    <div>
                      <Badge variant={card.ownership_type === 'company_operational' ? 'info' : 'neutral'} className="mb-1.5">
                        {card.ownership_type === 'company_operational' ? 'Kartu Operasional Kantor' : 'Kartu Pribadi'}
                      </Badge>
                      <CardTitle className="text-base">{card.label}</CardTitle>
                      <CardDescription className="font-mono text-xs mt-0.5">
                        {BANK_LABELS[card.issuer_bank] ?? card.issuer_bank} · {card.card_number_masked}
                      </CardDescription>
                    </div>
                    {card.is_low_balance && (
                      <Badge variant="danger" className="shrink-0">
                        Saldo Menipis
                      </Badge>
                    )}
                  </div>
                </CardHeader>
                <CardContent className="space-y-3">
                  <div className="rounded-xl bg-muted/40 border border-border p-3 flex items-center justify-between">
                    <div>
                      <span className="text-[11px] text-muted-foreground block">Saldo Terakhir</span>
                      <span className="text-lg font-bold text-foreground">
                        {formatIdr(card.last_known_balance)}
                      </span>
                    </div>
                    <div className="text-right">
                      <span className="text-[11px] text-muted-foreground block">Belum Diklaim</span>
                      <span className="text-sm font-semibold text-[var(--brand)]">
                        {card.unclaimed_transactions_count ?? 0} transaksi
                      </span>
                    </div>
                  </div>
                  <div className="text-[11px] text-muted-foreground flex items-center justify-between">
                    <span>Pemegang: {card.holder?.name || '-'}</span>
                    <span>
                      {card.last_tapped_at ? `Tap: ${new Date(card.last_tapped_at).toLocaleDateString('id-ID')}` : 'Belum pernah tap'}
                    </span>
                  </div>
                  <div className="flex items-center gap-2 pt-2 border-t border-border">
                    <Button
                      variant="outline"
                      size="sm"
                      className="flex-1 text-xs"
                      onClick={() => {
                        setSelectedCardId(card.id);
                        setSelectedTxIds([]);
                      }}
                    >
                      <Eye className="h-3.5 w-3.5 mr-1.5" />
                      Riwayat &amp; Klaim
                    </Button>
                  </div>
                </CardContent>
              </Card>
            ))}
          </div>
        )
      ) : claimsLoading ? (
        <div className="py-16 text-center text-sm text-muted-foreground">
          <Loader2 className="h-6 w-6 animate-spin mx-auto mb-2" />
          Memuat daftar klaim biaya...
        </div>
      ) : claimsList.length === 0 ? (
        <Card>
          <CardContent className="p-14 text-center space-y-2">
            <Receipt className="h-10 w-10 mx-auto text-muted-foreground/40" />
            <div className="font-semibold text-foreground">Tidak ada klaim pada tab ini</div>
            <p className="text-xs text-muted-foreground">
              Gunakan tombol &quot;Tap e-Money (NFC)&quot; atau &quot;Buat Klaim Biaya&quot; untuk mengajukan klaim baru.
            </p>
          </CardContent>
        </Card>
      ) : (
        <TableShell>
          <Table>
            <TableHead>
              <TableRow>
                <TableHeaderCell>No. Klaim &amp; Judul</TableHeaderCell>
                <TableHeaderCell>Pemohon &amp; Tipe</TableHeaderCell>
                <TableHeaderCell>Kategori &amp; Verifikasi</TableHeaderCell>
                <TableHeaderCell>Nominal</TableHeaderCell>
                <TableHeaderCell>Status &amp; Risk</TableHeaderCell>
                <TableHeaderCell className="text-right">Aksi</TableHeaderCell>
              </TableRow>
            </TableHead>
            <TableBody>
              {claimsList.map((claim) => {
                const st = CLAIM_STATUS_META[claim.status] ?? { label: claim.status, variant: 'neutral' as const };
                return (
                  <TableRow key={claim.id} className="hover:bg-muted/40">
                    <TableCell>
                      <div className="font-mono text-xs text-muted-foreground">{claim.claim_number}</div>
                      <div className="font-semibold text-sm text-foreground">{claim.title}</div>
                      {claim.lead?.company_name && (
                        <div className="text-[11px] text-muted-foreground">Lead: {claim.lead.company_name}</div>
                      )}
                      {claim.operational_purpose && (
                        <div className="text-[11px] text-muted-foreground">Tujuan: {claim.operational_purpose}</div>
                      )}
                    </TableCell>
                    <TableCell>
                      <div className="text-xs font-medium text-foreground">{claim.requester?.name || '-'}</div>
                      <Badge
                        variant={claim.claim_type === 'company_card_settlement' ? 'info' : 'neutral'}
                        className="mt-1 text-[10px]"
                      >
                        {claim.claim_type === 'company_card_settlement' ? 'Settlement Kartu Kantor' : 'Reimbursement'}
                      </Badge>
                    </TableCell>
                    <TableCell>
                      <div className="text-xs font-medium text-foreground">
                        {claim.category === 'sales_visit' ? 'Sales Visit' : 'Operasional Harian'}
                      </div>
                      <div className="mt-1">
                        {claim.verification_source?.startsWith('nfc_') ? (
                          <Badge variant="success" className="text-[10px] gap-1">
                            <Nfc className="h-3 w-3" /> NFC Verified
                          </Badge>
                        ) : (
                          <Badge variant="neutral" className="text-[10px]">
                            Manual / Struk
                          </Badge>
                        )}
                      </div>
                    </TableCell>
                    <TableCell>
                      <div className="font-bold text-sm text-foreground">{formatIdr(claim.total_amount_idr)}</div>
                      <div className="text-[11px] text-muted-foreground">{claim.items?.length ?? 0} item</div>
                    </TableCell>
                    <TableCell>
                      <div className="flex flex-col items-start gap-1">
                        <Badge variant={st.variant}>{st.label}</Badge>
                        {claim.risk_status !== 'clean' && (
                          <Badge variant={claim.risk_status === 'flagged' ? 'danger' : 'warning'} className="text-[10px] gap-1">
                            <ShieldAlert className="h-3 w-3" /> Risk: {claim.risk_status}
                          </Badge>
                        )}
                      </div>
                    </TableCell>
                    <TableCell className="text-right">
                      <Button
                        variant="outline"
                        size="sm"
                        className="h-8 text-xs"
                        onClick={() => {
                          setSelectedClaimId(claim.id);
                          setShowRejectInput(false);
                          setApprovalNote('');
                          setRejectReason('');
                        }}
                      >
                        <Eye className="h-3.5 w-3.5 mr-1" />
                        Detail &amp; Approval
                      </Button>
                    </TableCell>
                  </TableRow>
                );
              })}
            </TableBody>
          </Table>
        </TableShell>
      )}

      {/* ── MODAL 1: TAP E-MONEY (NFC) ── */}
      <Modal
        open={showTapModal}
        onOpenChange={(open) => {
          if (!open) {
            cancelEmoneyScan();
            setIsScanningNfc(false);
          }
          setShowTapModal(open);
        }}
        title="Baca Kartu e-Money (NFC)"
        description="Tempelkan kartu Mandiri e-Money, BCA Flazz Gen 2, BNI TapCash, atau BRI BRIZZI ke belakang HP Anda."
        size="lg"
      >
        <div className="space-y-4">
          <div className="grid sm:grid-cols-2 gap-3">
            <div>
              <label className="block text-xs font-medium text-muted-foreground mb-1">Konteks Tap</label>
              <Select value={tapContext} onChange={(e) => setTapContext(e.target.value as any)}>
                <option value="standalone_check">Cek Saldo &amp; Riwayat Harian</option>
                <option value="trip_start">Mulai Perjalanan (Saldo Awal)</option>
                <option value="clock_in">Saat Clock-In Visit Klien</option>
                <option value="clock_out">Saat Clock-Out / Selesai Visit</option>
                <option value="topup_verify">Verifikasi Top-Up Saldo</option>
              </Select>
            </div>
            <div>
              <label className="block text-xs font-medium text-muted-foreground mb-1">Kepemilikan Kartu Baru</label>
              <Select value={tapOwnership} onChange={(e) => setTapOwnership(e.target.value as any)}>
                <option value="personal">Kartu Pribadi (Reimbursement)</option>
                <option value="company_operational">Kartu Operasional Perusahaan</option>
              </Select>
            </div>
          </div>

          {isNativeNfcAvailable() ? (
            <div className="rounded-xl border border-dashed border-border bg-muted/30 p-6 text-center space-y-3">
              <div className="mx-auto flex h-14 w-14 items-center justify-center rounded-full bg-[color-mix(in_oklch,var(--brand)_15%,transparent)] text-[var(--brand)]">
                {isScanningNfc ? <Loader2 className="h-7 w-7 animate-spin" /> : <Nfc className="h-7 w-7" />}
              </div>
              <div className="text-sm font-semibold text-foreground">
                {isScanningNfc ? 'Menunggu kartu ditempelkan di belakang HP...' : 'Siap Membaca Kartu e-Money via NFC'}
              </div>
              <label className="inline-flex items-center gap-2 text-xs text-muted-foreground cursor-pointer">
                <input
                  type="checkbox"
                  checked={diagnosticMode}
                  onChange={(e) => setDiagnosticMode(e.target.checked)}
                />
                Aktifkan Diagnostic APDU Meta (untuk pengujian generasi kartu baru)
              </label>
              <div>
                <Button onClick={handleStartNativeScan} disabled={isScanningNfc || tapMutation.isPending}>
                  {isScanningNfc ? 'Sedang Memindai...' : 'Mulai Scan NFC Sekarang'}
                </Button>
              </div>
            </div>
          ) : (
            <div className="rounded-xl border border-border bg-muted/30 p-4 space-y-3">
              <div className="flex items-start gap-2 text-xs text-muted-foreground">
                <Smartphone className="h-4 w-4 text-[var(--brand)] shrink-0 mt-0.5" />
                <span>
                  Browser web tidak dapat membaca ISO-DEP/APDU kartu e-Money secara langsung. Gunakan aplikasi{' '}
                  <strong className="text-foreground">Leadsy Mobile (Android/iOS)</strong> untuk tap NFC otomatis, atau catat saldo kartu manual di bawah ini:
                </span>
              </div>
              <div className="grid sm:grid-cols-3 gap-2">
                <Select value={manualTapBank} onChange={(e) => setManualTapBank(e.target.value as EmoneyIssuerBank)}>
                  <option value="mandiri">Mandiri e-Money</option>
                  <option value="bca_flazz">BCA Flazz</option>
                  <option value="bni_tapcash">BNI TapCash</option>
                  <option value="bri_brizzi">BRI BRIZZI</option>
                </Select>
                <Input
                  value={manualTapCardNumber}
                  onChange={(e) => setManualTapCardNumber(e.target.value)}
                  placeholder="No. Kartu / 4 digit akhir"
                />
                <Input
                  type="number"
                  value={manualTapBalance}
                  onChange={(e) => setManualTapBalance(e.target.value)}
                  placeholder="Saldo saat ini (Rp)"
                />
              </div>
              <div className="flex justify-end">
                <Button
                  size="sm"
                  disabled={!manualTapCardNumber.trim() || !manualTapBalance || tapMutation.isPending}
                  onClick={() =>
                    tapMutation.mutate({
                      card_number: manualTapCardNumber.trim(),
                      issuer_bank: manualTapBank,
                      ownership_type: tapOwnership,
                      balance_idr: Number(manualTapBalance),
                      tap_context: tapContext,
                      device_platform: 'web',
                    })
                  }
                >
                  {tapMutation.isPending && <Loader2 className="h-3.5 w-3.5 animate-spin mr-1.5" />}
                  Catat Saldo Tap
                </Button>
              </div>
            </div>
          )}

          {tapResult && (
            <div className="rounded-xl border border-[color-mix(in_oklch,var(--status-success)_35%,transparent)] bg-[color-mix(in_oklch,var(--status-success)_8%,transparent)] p-4 space-y-3">
              <div className="flex items-center justify-between">
                <div>
                  <div className="text-xs font-semibold text-[var(--status-success)]">Tap Berhasil Dicatat</div>
                  <div className="text-base font-bold text-foreground">
                    {tapResult.card.label} · {formatIdr(tapResult.card.last_known_balance)}
                  </div>
                  <div className="text-xs text-muted-foreground font-mono">
                    {BANK_LABELS[tapResult.card.issuer_bank]} · {tapResult.card.card_number_masked}
                  </div>
                </div>
                {tapResult.detected_spend_idr > 0 && (
                  <Badge variant="info">Terpakai: {formatIdr(tapResult.detected_spend_idr)}</Badge>
                )}
                {tapResult.detected_topup_idr > 0 && (
                  <Badge variant="success">Top-Up: +{formatIdr(tapResult.detected_topup_idr)}</Badge>
                )}
              </div>

              {tapResult.unclaimed_transactions?.length > 0 && (
                <div className="pt-2 border-t border-border">
                  <div className="text-xs font-medium text-foreground mb-2">
                    {tapResult.unclaimed_transactions.length} Transaksi Belum Diklaim ditemukan di chip kartu:
                  </div>
                  <Button
                    size="sm"
                    onClick={() => {
                      setShowTapModal(false);
                      setSelectedCardId(tapResult.card.id);
                    }}
                  >
                    Pilih Transaksi &amp; Buat Klaim <ArrowRight className="h-3.5 w-3.5 ml-1.5" />
                  </Button>
                </div>
              )}
            </div>
          )}
        </div>
      </Modal>

      {/* ── MODAL 2: REGISTER CARD ── */}
      <Modal
        open={showRegisterCardModal}
        onOpenChange={setShowRegisterCardModal}
        title="Daftarkan Kartu e-Money"
        description="Nomor kartu otomatis di-masking dan di-hash (SHA-256) sesuai kepatuhan UU PDP."
        size="md"
        footer={
          <>
            <Button variant="outline" onClick={() => setShowRegisterCardModal(false)}>
              Batal
            </Button>
            <Button
              disabled={!cardForm.label.trim() || !cardForm.card_number.trim() || registerCardMutation.isPending}
              onClick={() => registerCardMutation.mutate()}
            >
              {registerCardMutation.isPending && <Loader2 className="h-3.5 w-3.5 animate-spin mr-1.5" />}
              Simpan Kartu
            </Button>
          </>
        }
      >
        <div className="space-y-3">
          <div>
            <label className="block text-xs font-medium text-muted-foreground mb-1">Label Kartu *</label>
            <Input
              value={cardForm.label}
              onChange={(e) => setCardForm((f) => ({ ...f, label: e.target.value }))}
              placeholder="cth: Mandiri e-Money Pribadi / Flazz Operasional #1"
            />
          </div>
          <div className="grid grid-cols-2 gap-3">
            <div>
              <label className="block text-xs font-medium text-muted-foreground mb-1">Bank Penerbit *</label>
              <Select
                value={cardForm.issuer_bank}
                onChange={(e) => setCardForm((f) => ({ ...f, issuer_bank: e.target.value as EmoneyIssuerBank }))}
              >
                <option value="mandiri">Mandiri e-Money</option>
                <option value="bca_flazz">BCA Flazz</option>
                <option value="bni_tapcash">BNI TapCash</option>
                <option value="bri_brizzi">BRI BRIZZI</option>
                <option value="other">Lainnya</option>
              </Select>
            </div>
            <div>
              <label className="block text-xs font-medium text-muted-foreground mb-1">Kepemilikan *</label>
              <Select
                value={cardForm.ownership_type}
                onChange={(e) => setCardForm((f) => ({ ...f, ownership_type: e.target.value as any }))}
              >
                <option value="personal">Kartu Pribadi (Reimbursement)</option>
                <option value="company_operational">Kartu Operasional Perusahaan</option>
              </Select>
            </div>
          </div>
          <div>
            <label className="block text-xs font-medium text-muted-foreground mb-1">Nomor Kartu (16 Digit) *</label>
            <Input
              value={cardForm.card_number}
              onChange={(e) => setCardForm((f) => ({ ...f, card_number: e.target.value }))}
              placeholder="6032981234567890"
            />
          </div>
          <div className="grid grid-cols-2 gap-3">
            <div>
              <label className="block text-xs font-medium text-muted-foreground mb-1">Saldo Saat Ini (Rp)</label>
              <Input
                type="number"
                value={cardForm.last_known_balance}
                onChange={(e) => setCardForm((f) => ({ ...f, last_known_balance: e.target.value }))}
                placeholder="150000"
              />
            </div>
            <div>
              <label className="block text-xs font-medium text-muted-foreground mb-1">Alert Saldo Min (Rp)</label>
              <Input
                type="number"
                value={cardForm.low_balance_threshold}
                onChange={(e) => setCardForm((f) => ({ ...f, low_balance_threshold: e.target.value }))}
                placeholder="100000"
              />
            </div>
          </div>
        </div>
      </Modal>

      {/* ── MODAL 3: CARD TRANSACTIONS & SELECT TO CLAIM ── */}
      <Modal
        open={Boolean(selectedCardId)}
        onOpenChange={(open) => !open && setSelectedCardId(null)}
        title={cardDetail?.card ? `${cardDetail.card.label} (${cardDetail.card.card_number_masked})` : 'Riwayat Kartu e-Money'}
        description="Centang transaksi tol/parkir dari chip NFC untuk membuat klaim terverifikasi (anti-double-claim)."
        size="lg"
        footer={
          <>
            <Button variant="outline" onClick={() => setSelectedCardId(null)}>
              Tutup
            </Button>
            <Button
              disabled={selectedTxIds.length === 0 || !cardDetail?.card}
              onClick={() => cardDetail?.card && handleOpenClaimFromTransactions(cardDetail.card, selectedTxIds)}
            >
              Buat Klaim ({selectedTxIds.length} Transaksi)
            </Button>
          </>
        }
      >
        {cardTxLoading ? (
          <div className="py-10 text-center text-xs text-muted-foreground">
            <Loader2 className="h-5 w-5 animate-spin mx-auto mb-2" />
            Memuat transaksi kartu...
          </div>
        ) : (
          <div className="space-y-4">
            <div className="space-y-2 max-h-72 overflow-y-auto">
              {(cardDetail?.transactions ?? []).length === 0 ? (
                <p className="text-xs text-muted-foreground py-6 text-center">
                  Belum ada riwayat transaksi chip yang tersimpan. Tap kartu via Leadsy Mobile NFC terlebih dahulu.
                </p>
              ) : (
                (cardDetail?.transactions ?? []).map((tx: any) => {
                  const isClaimed = Boolean(tx.expense_claim_item_id);
                  const isDebit = tx.tx_type === 'debit';
                  const checked = selectedTxIds.includes(tx.id);
                  return (
                    <label
                      key={tx.id}
                      className={`flex items-center justify-between gap-3 p-3 rounded-xl border border-border ${
                        isClaimed || !isDebit ? 'opacity-60 bg-muted/30' : 'bg-card hover:bg-muted/30 cursor-pointer'
                      }`}
                    >
                      <div className="flex items-center gap-3">
                        <input
                          type="checkbox"
                          disabled={isClaimed || !isDebit}
                          checked={checked}
                          onChange={(e) => {
                            setSelectedTxIds((prev) =>
                              e.target.checked ? [...prev, tx.id] : prev.filter((id) => id !== tx.id)
                            );
                          }}
                        />
                        <div>
                          <div className="text-xs font-semibold text-foreground">
                            {tx.merchant_hint || tx.terminal_code || (isDebit ? 'Pemakaian e-Money' : 'Top-Up Saldo')}
                          </div>
                          <div className="text-[11px] text-muted-foreground">
                            {tx.occurred_at ? new Date(tx.occurred_at).toLocaleString('id-ID') : 'Waktu tidak tersedia'}
                            {tx.balance_after_idr != null ? ` · Saldo akhir ${formatIdr(tx.balance_after_idr)}` : ''}
                          </div>
                        </div>
                      </div>
                      <div className="text-right">
                        <div className={`text-xs font-bold ${isDebit ? 'text-foreground' : 'text-[var(--status-success)]'}`}>
                          {isDebit ? '-' : '+'}
                          {formatIdr(tx.amount_idr)}
                        </div>
                        {isClaimed && <Badge variant="neutral" className="text-[10px]">Sudah Diklaim</Badge>}
                      </div>
                    </label>
                  );
                })
              )}
            </div>

            {(cardDetail?.recent_taps ?? []).length >= 2 && (
              <div className="pt-3 border-t border-border flex items-center justify-between text-xs">
                <span className="text-muted-foreground">
                  Kartu tidak menampilkan detail riwayat? Gunakan mode <strong>Selisih Tap Awal–Akhir</strong>.
                </span>
                <Button
                  variant="outline"
                  size="sm"
                  onClick={() => {
                    const taps = cardDetail.recent_taps;
                    setSelectedCardId(null);
                    setClaimMode('nfc_delta');
                    setClaimForm((prev) => ({
                      ...prev,
                      emoney_card_id: String(cardDetail.card.id),
                      start_tap_log_id: String(taps[1].id),
                      end_tap_log_id: String(taps[0].id),
                      title: `Selisih Saldo ${cardDetail.card.label}`,
                    }));
                    setShowCreateClaimModal(true);
                  }}
                >
                  Pakai Selisih Saldo
                </Button>
              </div>
            )}
          </div>
        )}
      </Modal>

      {/* ── MODAL 4: CREATE EXPENSE CLAIM ── */}
      <Modal
        open={showCreateClaimModal}
        onOpenChange={setShowCreateClaimModal}
        title="Buat Klaim Biaya (Visit / Operasional Harian)"
        description="Klaim akan diajukan bertahap ke Atasan/Manager lalu ke Finance."
        size="lg"
        footer={
          <>
            <Button variant="outline" onClick={() => setShowCreateClaimModal(false)}>
              Batal
            </Button>
            <Button
              disabled={!claimForm.title.trim() || createClaimMutation.isPending}
              onClick={() => createClaimMutation.mutate()}
            >
              {createClaimMutation.isPending && <Loader2 className="h-3.5 w-3.5 animate-spin mr-1.5" />}
              {claimForm.submit_now ? 'Simpan & Ajukan ke Atasan' : 'Simpan Draft'}
            </Button>
          </>
        }
      >
        <div className="space-y-4">
          <div className="grid sm:grid-cols-2 gap-3">
            <div>
              <label className="block text-xs font-medium text-muted-foreground mb-1">Judul Klaim *</label>
              <Input
                value={claimForm.title}
                onChange={(e) => setClaimForm((f) => ({ ...f, title: e.target.value }))}
                placeholder="cth: Tol & Parkir Visit PT ABC / Antar Dokumen Kontrak"
              />
            </div>
            <div>
              <label className="block text-xs font-medium text-muted-foreground mb-1">Kategori Biaya *</label>
              <Select
                value={claimForm.category}
                onChange={(e) => setClaimForm((f) => ({ ...f, category: e.target.value as any }))}
              >
                <option value="sales_visit">Field Sales Visit (Terikat Lead)</option>
                <option value="daily_operational">Operasional Harian (Non-Visit)</option>
              </Select>
            </div>
          </div>

          <div className="grid sm:grid-cols-2 gap-3">
            {claimForm.category === 'sales_visit' ? (
              <div>
                <label className="block text-xs font-medium text-muted-foreground mb-1">Lead / Perusahaan Dikunjungi</label>
                <Select
                  value={claimForm.lead_id}
                  onChange={(e) => setClaimForm((f) => ({ ...f, lead_id: e.target.value }))}
                >
                  <option value="">— Pilih Lead (opsional) —</option>
                  {leadsList.map((l: any) => (
                    <option key={l.id} value={String(l.id)}>
                      {l.company_name}
                    </option>
                  ))}
                </Select>
              </div>
            ) : (
              <div>
                <label className="block text-xs font-medium text-muted-foreground mb-1">Tujuan Operasional</label>
                <Select
                  value={claimForm.operational_purpose}
                  onChange={(e) => setClaimForm((f) => ({ ...f, operational_purpose: e.target.value }))}
                >
                  {OPERATIONAL_PURPOSES.map((p) => (
                    <option key={p} value={p}>
                      {p}
                    </option>
                  ))}
                </Select>
              </div>
            )}

            <div>
              <label className="block text-xs font-medium text-muted-foreground mb-1">Jenis Klaim / Kartu</label>
              <Select
                value={claimForm.claim_type}
                onChange={(e) => setClaimForm((f) => ({ ...f, claim_type: e.target.value as any }))}
              >
                <option value="">Otomatis (sesuai tipe kartu)</option>
                <option value="reimbursement">Reimbursement (Kartu Pribadi — Ganti ke Staf)</option>
                <option value="company_card_settlement">Settlement Kartu Operasional Perusahaan</option>
              </Select>
            </div>
          </div>

          {claimMode === 'nfc_tx' ? (
            <div className="rounded-xl border border-[color-mix(in_oklch,var(--status-success)_35%,transparent)] bg-[color-mix(in_oklch,var(--status-success)_8%,transparent)] p-3 text-xs flex items-center justify-between">
              <span className="font-medium text-foreground">
                <Nfc className="inline h-4 w-4 mr-1.5 text-[var(--status-success)]" />
                {selectedTxIds.length} transaksi e-Money terverifikasi NFC dipilih.
              </span>
              <Button variant="ghost" size="xs" onClick={() => setClaimMode('manual')}>
                Ganti Manual
              </Button>
            </div>
          ) : claimMode === 'nfc_delta' ? (
            <div className="rounded-xl border border-border bg-muted/30 p-3 text-xs space-y-2">
              <div className="font-semibold text-foreground">Mode Selisih Saldo NFC (Tap Awal → Tap Akhir)</div>
              <div className="grid grid-cols-2 gap-2">
                <Input
                  value={claimForm.start_tap_log_id}
                  onChange={(e) => setClaimForm((f) => ({ ...f, start_tap_log_id: e.target.value }))}
                  placeholder="ID Tap Awal"
                />
                <Input
                  value={claimForm.end_tap_log_id}
                  onChange={(e) => setClaimForm((f) => ({ ...f, end_tap_log_id: e.target.value }))}
                  placeholder="ID Tap Akhir"
                />
              </div>
            </div>
          ) : (
            <div className="space-y-2">
              <div className="flex items-center justify-between">
                <label className="text-xs font-medium text-muted-foreground">Rincian Biaya</label>
                <Button
                  type="button"
                  variant="ghost"
                  size="xs"
                  onClick={() =>
                    setManualItems((prev) => [...prev, { expense_type: 'parking', description: '', amount_idr: '' }])
                  }
                >
                  <Plus className="h-3 w-3 mr-1" /> Tambah Item
                </Button>
              </div>
              {manualItems.map((item, idx) => (
                <div key={idx} className="grid grid-cols-12 gap-2">
                  <div className="col-span-3">
                    <Select
                      value={item.expense_type}
                      onChange={(e) =>
                        setManualItems((prev) =>
                          prev.map((row, i) => (i === idx ? { ...row, expense_type: e.target.value } : row))
                        )
                      }
                    >
                      <option value="toll">Tol</option>
                      <option value="parking">Parkir</option>
                      <option value="fuel">BBM</option>
                      <option value="transport">Transport</option>
                      <option value="meal">Konsumsi</option>
                      <option value="other">Lainnya</option>
                    </Select>
                  </div>
                  <div className="col-span-6">
                    <Input
                      value={item.description}
                      onChange={(e) =>
                        setManualItems((prev) =>
                          prev.map((row, i) => (i === idx ? { ...row, description: e.target.value } : row))
                        )
                      }
                      placeholder="cth: Tol Dalam Kota / Parkir Mall"
                    />
                  </div>
                  <div className="col-span-3">
                    <Input
                      type="number"
                      value={item.amount_idr}
                      onChange={(e) =>
                        setManualItems((prev) =>
                          prev.map((row, i) => (i === idx ? { ...row, amount_idr: e.target.value } : row))
                        )
                      }
                      placeholder="Nominal Rp"
                    />
                  </div>
                </div>
              ))}
            </div>
          )}

          <div>
            <label className="block text-xs font-medium text-muted-foreground mb-1">
              Lampiran Struk / Screenshot e-Money (Opsional — JPG/PNG/PDF maks 10MB)
            </label>
            <Input
              type="file"
              accept=".jpg,.jpeg,.png,.webp,.pdf"
              onChange={(e) => setClaimForm((f) => ({ ...f, receipt_file: e.target.files?.[0] ?? null }))}
            />
          </div>

          <div>
            <label className="block text-xs font-medium text-muted-foreground mb-1">Catatan Tambahan</label>
            <Textarea
              rows={2}
              value={claimForm.notes}
              onChange={(e) => setClaimForm((f) => ({ ...f, notes: e.target.value }))}
              placeholder="Keterangan singkat rute atau keperluan..."
            />
          </div>

          <label className="flex items-center gap-2 text-xs text-foreground cursor-pointer">
            <input
              type="checkbox"
              checked={claimForm.submit_now}
              onChange={(e) => setClaimForm((f) => ({ ...f, submit_now: e.target.checked }))}
            />
            Langsung ajukan ke Atasan/Manager setelah disimpan
          </label>
        </div>
      </Modal>

      {/* ── MODAL 5: CLAIM DETAIL & STEP-BY-STEP APPROVAL ── */}
      <Modal
        open={Boolean(selectedClaimId)}
        onOpenChange={(open) => !open && setSelectedClaimId(null)}
        title={claimDetail ? `${claimDetail.claim_number} — ${claimDetail.title}` : 'Detail Klaim Biaya'}
        size="lg"
      >
        {claimDetailLoading || !claimDetail ? (
          <div className="py-10 text-center text-xs text-muted-foreground">
            <Loader2 className="h-5 w-5 animate-spin mx-auto mb-2" />
            Memuat detail klaim...
          </div>
        ) : (
          <div className="space-y-5">
            {/* 4-Step Approval Progress Stepper */}
            <div className="grid grid-cols-4 gap-2 text-center text-[11px]">
              {[
                { key: 'submitted', label: '1. Diajukan', done: Boolean(claimDetail.submitted_at) },
                { key: 'manager', label: '2. Atasan/Manager', done: Boolean(claimDetail.manager_approved_at) || ['manager_approved', 'finance_approved', 'paid', 'settled'].includes(claimDetail.status) },
                { key: 'finance', label: '3. Finance', done: Boolean(claimDetail.finance_approved_at) || ['finance_approved', 'paid', 'settled'].includes(claimDetail.status) },
                { key: 'settled', label: claimDetail.claim_type === 'company_card_settlement' ? '4. Settled' : '4. Paid', done: ['paid', 'settled'].includes(claimDetail.status) },
              ].map((step) => (
                <div
                  key={step.key}
                  className={`p-2 rounded-lg border text-xs font-medium ${
                    claimDetail.status === 'rejected'
                      ? 'border-border bg-muted/30 text-muted-foreground'
                      : step.done
                        ? 'border-[color-mix(in_oklch,var(--status-success)_35%,transparent)] bg-[color-mix(in_oklch,var(--status-success)_10%,transparent)] text-[var(--status-success)]'
                        : 'border-border bg-card text-muted-foreground'
                  }`}
                >
                  {step.label}
                </div>
              ))}
            </div>

            {/* Summary grid */}
            <div className="grid sm:grid-cols-3 gap-3 text-xs rounded-xl border border-border bg-muted/20 p-3.5">
              <div>
                <span className="text-muted-foreground block">Pemohon</span>
                <span className="font-semibold text-foreground">{claimDetail.requester?.name}</span>
              </div>
              <div>
                <span className="text-muted-foreground block">Atasan / Approver 1</span>
                <span className="font-semibold text-foreground">{claimDetail.manager?.name || 'Langsung ke Finance'}</span>
              </div>
              <div>
                <span className="text-muted-foreground block">Total Nominal</span>
                <span className="font-bold text-base text-foreground">{formatIdr(claimDetail.total_amount_idr)}</span>
              </div>
            </div>

            {/* Risk Signals */}
            {Array.isArray(claimDetail.risk_signals) && claimDetail.risk_signals.length > 0 && (
              <div className="rounded-xl border border-[color-mix(in_oklch,var(--status-warning)_35%,transparent)] bg-[color-mix(in_oklch,var(--status-warning)_10%,transparent)] p-3 text-xs">
                <div className="font-semibold text-[var(--status-warning)] flex items-center gap-1.5">
                  <ShieldAlert className="h-4 w-4" /> Indikator Anti-Fraud ({claimDetail.risk_status})
                </div>
                <ul className="list-disc pl-5 mt-1 text-muted-foreground">
                  {claimDetail.risk_signals.map((sig: string) => (
                    <li key={sig}>{sig.replace(/_/g, ' ')}</li>
                  ))}
                </ul>
              </div>
            )}

            {/* Items */}
            <div className="space-y-2">
              <div className="text-xs font-semibold text-foreground">Rincian Pengeluaran</div>
              {(claimDetail.items ?? []).map((item: any) => (
                <div
                  key={item.id}
                  className="flex items-center justify-between p-2.5 rounded-lg border border-border bg-card text-xs"
                >
                  <div>
                    <span className="font-medium text-foreground">{item.description}</span>
                    <div className="text-[11px] text-muted-foreground flex items-center gap-2 mt-0.5">
                      <span className="uppercase">{item.expense_type}</span>
                      {item.is_nfc_verified && (
                        <span className="text-[var(--status-success)] font-medium flex items-center gap-0.5">
                          <ShieldCheck className="h-3 w-3" /> NFC Verified
                        </span>
                      )}
                    </div>
                  </div>
                  <div className="font-bold text-foreground">{formatIdr(item.amount_idr)}</div>
                </div>
              ))}
            </div>

            {/* Approval Audit Timeline */}
            {Array.isArray(claimDetail.approval_logs) && claimDetail.approval_logs.length > 0 && (
              <div className="space-y-2">
                <div className="text-xs font-semibold text-foreground">Riwayat Approval (Step-by-Step)</div>
                <div className="space-y-1.5">
                  {claimDetail.approval_logs.map((log: any) => (
                    <div key={log.id} className="text-xs p-2.5 rounded-lg border border-border bg-muted/20 flex items-start justify-between gap-3">
                      <div>
                        <span className="font-semibold text-foreground capitalize">{log.step.replace(/_/g, ' ')}</span>
                        <span className="text-muted-foreground"> oleh {log.actor?.name}</span>
                        {log.notes && <p className="text-muted-foreground mt-0.5">{log.notes}</p>}
                      </div>
                      <span className="text-[11px] text-muted-foreground shrink-0">
                        {new Date(log.acted_at).toLocaleString('id-ID')}
                      </span>
                    </div>
                  ))}
                </div>
              </div>
            )}

            {/* Action Panel for Manager / Finance / Requester */}
            {['draft', 'submitted', 'manager_approved', 'finance_approved'].includes(claimDetail.status) && (
              <div className="pt-3 border-t border-border space-y-3">
                {showRejectInput ? (
                  <div className="space-y-2">
                    <Textarea
                      rows={2}
                      value={rejectReason}
                      onChange={(e) => setRejectReason(e.target.value)}
                      placeholder="Tuliskan alasan penolakan (wajib)..."
                    />
                    <div className="flex justify-end gap-2">
                      <Button variant="outline" size="sm" onClick={() => setShowRejectInput(false)}>
                        Batal
                      </Button>
                      <Button
                        variant="destructive"
                        size="sm"
                        disabled={rejectReason.trim().length < 3 || actionMutation.isPending}
                        onClick={() =>
                          actionMutation.mutate({
                            claimId: claimDetail.id,
                            action: 'reject',
                            payload: { reason: rejectReason.trim() },
                          })
                        }
                      >
                        Konfirmasi Tolak Klaim
                      </Button>
                    </div>
                  </div>
                ) : (
                  <>
                    <Input
                      value={approvalNote}
                      onChange={(e) => setApprovalNote(e.target.value)}
                      placeholder="Catatan persetujuan (opsional)..."
                    />
                    <div className="flex flex-wrap items-center justify-end gap-2">
                      {claimDetail.status === 'draft' && (
                        <Button
                          size="sm"
                          disabled={actionMutation.isPending}
                          onClick={() =>
                            actionMutation.mutate({
                              claimId: claimDetail.id,
                              action: 'submit',
                              payload: { notes: approvalNote || undefined },
                            })
                          }
                        >
                          Ajukan ke Atasan
                        </Button>
                      )}

                      {claimDetail.status === 'submitted' && overview.can_approve_manager && (
                        <>
                          <Button variant="outline" size="sm" onClick={() => setShowRejectInput(true)}>
                            <XCircle className="h-3.5 w-3.5 mr-1 text-[var(--status-danger)]" />
                            Tolak
                          </Button>
                          <Button
                            size="sm"
                            disabled={actionMutation.isPending}
                            onClick={() =>
                              actionMutation.mutate({
                                claimId: claimDetail.id,
                                action: 'approve-manager',
                                payload: { notes: approvalNote || undefined },
                              })
                            }
                          >
                            <CheckCircle2 className="h-3.5 w-3.5 mr-1.5" />
                            Approve (Atasan → Finance)
                          </Button>
                        </>
                      )}

                      {claimDetail.status === 'manager_approved' && overview.can_approve_finance && (
                        <>
                          <Button variant="outline" size="sm" onClick={() => setShowRejectInput(true)}>
                            <XCircle className="h-3.5 w-3.5 mr-1 text-[var(--status-danger)]" />
                            Tolak
                          </Button>
                          <Button
                            variant="outline"
                            size="sm"
                            disabled={actionMutation.isPending}
                            onClick={() =>
                              actionMutation.mutate({
                                claimId: claimDetail.id,
                                action: 'approve-finance',
                                payload: { notes: approvalNote || undefined, settle_immediately: false },
                              })
                            }
                          >
                            Approve Finance Saja
                          </Button>
                          <Button
                            size="sm"
                            disabled={actionMutation.isPending}
                            onClick={() =>
                              actionMutation.mutate({
                                claimId: claimDetail.id,
                                action: 'approve-finance',
                                payload: { notes: approvalNote || undefined, settle_immediately: true },
                              })
                            }
                          >
                            <CheckCircle2 className="h-3.5 w-3.5 mr-1.5" />
                            {claimDetail.claim_type === 'company_card_settlement'
                              ? 'Approve & Settle'
                              : 'Approve & Tandai Paid'}
                          </Button>
                        </>
                      )}

                      {claimDetail.status === 'finance_approved' && overview.can_approve_finance && (
                        <Button
                          size="sm"
                          disabled={actionMutation.isPending}
                          onClick={() =>
                            actionMutation.mutate({
                              claimId: claimDetail.id,
                              action: 'settle',
                              payload: { notes: approvalNote || undefined },
                            })
                          }
                        >
                          <CheckCircle2 className="h-3.5 w-3.5 mr-1.5" />
                          {claimDetail.claim_type === 'company_card_settlement'
                            ? 'Tandai Settled'
                            : 'Tandai Paid (Dibayarkan)'}
                        </Button>
                      )}
                    </div>
                  </>
                )}
              </div>
            )}
          </div>
        )}
      </Modal>
    </div>
  );
}
