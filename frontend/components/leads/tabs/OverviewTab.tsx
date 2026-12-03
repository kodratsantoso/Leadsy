'use client';

import React, { useState } from 'react';
import Link from 'next/link';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import {
  Building2,
  Pencil,
  ExternalLink,
  User,
  Star,
  Plus,
  DollarSign,
  Target,
  ShieldCheck,
  Activity,
  CornerDownRight,
  MapPin,
  Factory,
  Layers,
  Loader2,
  Sparkles,
  Trash2,
  Newspaper,
} from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { Input } from '@/components/ui/input';
import { Select } from '@/components/ui/select';
import { Modal } from '@/components/ui/modal';
import { useToast } from '@/components/ui/toast';
import { apiFetch } from '@/lib/apiFetch';
import { describeThrown, readApiError } from '@/lib/apiError';
import { toDisplayList, toDisplayText } from '@/lib/utils';
import { SalesCadenceStatusCard } from '@/components/leads/SalesCadenceStatusCard';
import { NextBestActionPanel } from '@/components/leads/NextBestActionPanel';
import { APIProvider, Map, AdvancedMarker } from '@vis.gl/react-google-maps';
import { useGoogleMapsTheme } from '@/lib/maps-theme';
import type { LeadOfficeLocation } from '@/types/api';

export interface OverviewTabProps {
  leadId: string | number;
  leadData: any;
  contacts: any[];
  progressData: any;
  activitiesList: any[];
  formatCurrency: (amount?: number | null) => string;
  openEditCompanyInfo: () => void;
  setActiveTab: (tab: string) => void;
  setIsCadenceModalOpen: (open: boolean) => void;
  setShowAddContact: (show: boolean) => void;
  setAddContactMode: (mode: 'manual' | 'google' | 'linkedin' | 'deep') => void;
  setEnrichmentFeedback: (feedback: any) => void;
  mapsEnabled?: boolean;
  mapsApiKey?: string;
  mapCenter?: { lat: number; lng: number } | null;
  geocodeFeedback?: string | null;
}

export function OverviewTab({
  leadId,
  leadData,
  contacts,
  progressData,
  activitiesList,
  formatCurrency,
  openEditCompanyInfo,
  setActiveTab,
  setIsCadenceModalOpen,
  setShowAddContact,
  setAddContactMode,
  setEnrichmentFeedback,
  mapsEnabled,
  mapsApiKey,
  mapCenter,
  geocodeFeedback,
}: OverviewTabProps) {
  const qc = useQueryClient();
  const toast = useToast();
  const { colorScheme: mapColorScheme, styles: mapStyles } = useGoogleMapsTheme();

  const [showAddSiteModal, setShowAddSiteModal] = useState(false);
  const [deletingSite, setDeletingSite] = useState<LeadOfficeLocation | null>(null);
  const [siteForm, setSiteForm] = useState({
    location_type: 'Branch / Site',
    label: '',
    city: '',
    province: '',
    address: '',
    is_primary: false,
  });

  const aiProfile =
    leadData?.ai_profile_json && typeof leadData.ai_profile_json === 'object'
      ? leadData.ai_profile_json
      : null;

  const relationalLocations: LeadOfficeLocation[] = Array.isArray(leadData?.office_locations)
    ? leadData.office_locations
    : [];

  const productBrands: string[] = toDisplayList(aiProfile?.product_brands);

  const legalNameLabel = toDisplayText(leadData?.legal_name);
  const ownershipLabel = toDisplayText(leadData?.ownership_type);
  const industryLabel = toDisplayText(leadData?.industry);
  const subIndustryLabel = toDisplayText(leadData?.subIndustry ?? leadData?.sub_industry);
  const rawBusinessCategory = leadData?.businessCategory ?? leadData?.business_category;
  const businessCategoryLabel = toDisplayText(rawBusinessCategory);
  const businessCategoryCode =
    rawBusinessCategory && typeof rawBusinessCategory === 'object'
      ? toDisplayText((rawBusinessCategory as Record<string, unknown>).code)
      : '';
  const businessCategoryRole =
    rawBusinessCategory && typeof rawBusinessCategory === 'object'
      ? toDisplayText((rawBusinessCategory as Record<string, unknown>).channel_role)
      : '';
  const companySizeLabel = toDisplayText(leadData?.company_size_estimate);
  const yearEstablishedLabel = toDisplayText(leadData?.year_established);
  const operationalScopeLabel = toDisplayText(leadData?.operational_scope);
  const whatsappLabel = toDisplayText(leadData?.whatsapp);
  const productLabel = toDisplayText(leadData?.product);
  const certificationsLabel = toDisplayText(aiProfile?.certifications_or_registrations);
  const customerStoryText = toDisplayText(leadData?.customer_story) || toDisplayText(aiProfile?.customer_story);
  const coreProductText = toDisplayText(aiProfile?.core_product);
  const specializationText = toDisplayText(aiProfile?.specialization);
  const businessModelText = toDisplayText(aiProfile?.business_model);
  const targetMarketText = toDisplayText(aiProfile?.target_market);
  const corporateStructureText = toDisplayText(aiProfile?.corporate_structure);
  const manufacturingCapabilityText = toDisplayText(aiProfile?.manufacturing_capability);

  const invalidateLeadQueries = () => {
    qc.invalidateQueries({ queryKey: ['lead', leadId] });
    qc.invalidateQueries({ queryKey: ['lead', String(leadId)] });
    qc.invalidateQueries({ queryKey: ['leads', leadId] });
    qc.invalidateQueries({ queryKey: ['leads', String(leadId)] });
    qc.invalidateQueries({ queryKey: ['leads'] });
  };

  const addSiteMutation = useMutation({
    mutationFn: async () => {
      const res = await apiFetch(`/leads/${leadId}/office-locations`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(siteForm),
      });
      if (!res.ok) {
        const err = await readApiError(res, 'Gagal menambahkan lokasi.');
        throw new Error(err.detail ? `${err.title}: ${err.detail}` : err.title);
      }
      return res.json();
    },
    onSuccess: () => {
      toast.success('Lokasi kantor/cabang berhasil ditambahkan.');
      setShowAddSiteModal(false);
      setSiteForm({
        location_type: 'Branch / Site',
        label: '',
        city: '',
        province: '',
        address: '',
        is_primary: false,
      });
      invalidateLeadQueries();
    },
    onError: (err: unknown) => toast.error(describeThrown(err).title),
  });

  const deleteSiteMutation = useMutation({
    mutationFn: async (locationId: number) => {
      const res = await apiFetch(`/leads/${leadId}/office-locations/${locationId}`, {
        method: 'DELETE',
      });
      if (!res.ok) {
        const err = await readApiError(res, 'Gagal menghapus lokasi.');
        throw new Error(err.title);
      }
      return res.json();
    },
    onSuccess: () => {
      toast.success('Lokasi berhasil dihapus.');
      setDeletingSite(null);
      invalidateLeadQueries();
    },
    onError: (err: unknown) => toast.error(describeThrown(err).title),
  });

  const provCounts =
    leadData?.discoveryRecord?.completeness_details?.provenance_counts ??
    leadData?.discoveryRecord?.provenance_counts ??
    {};

  return (
    <div className="space-y-6">
      {/* Sales Cadence Multi-Touch Status Card */}
      <SalesCadenceStatusCard
        leadId={Number(leadId)}
        leadName={leadData?.company_name || 'Lead'}
        onOpenEnrollModal={() => setIsCadenceModalOpen(true)}
      />

      {/* AI Next Best Action Recommendations Engine */}
      <NextBestActionPanel
        leadId={leadId}
        onNavigateTab={(tab) => setActiveTab(tab)}
        onOpenModal={(modal) => {
          if (modal === 'cadence') setIsCadenceModalOpen(true);
        }}
      />

      {/* Row 1: Company Profile + Key Contacts */}
      <div className="grid gap-6 md:grid-cols-2">
        {/* Company Profile */}
        <div className="rounded-lg border border-border bg-card p-6">
          <div className="mb-4 flex items-center justify-between">
            <div className="flex items-center gap-2">
              <Building2 className="h-4 w-4 text-[var(--brand)]" />
              <h3 className="font-semibold">Company Profile</h3>
            </div>
            <Button variant="ghost" size="icon-sm" onClick={openEditCompanyInfo} title="Edit lead information">
              <Pencil className="h-3.5 w-3.5" />
            </Button>
          </div>
          <div className="space-y-3 text-sm">
            {legalNameLabel && (
              <div className="flex flex-wrap items-center gap-2">
                <span className="text-muted-foreground">Legal Entity:</span>
                <span className="font-semibold text-foreground">{legalNameLabel}</span>
                {ownershipLabel && (
                  <Badge variant="brand">{ownershipLabel}</Badge>
                )}
              </div>
            )}
            {!legalNameLabel && ownershipLabel && (
              <div>
                <span className="text-muted-foreground">Ownership:</span>{' '}
                <Badge variant="brand">{ownershipLabel}</Badge>
              </div>
            )}
            <div><span className="text-muted-foreground">Industry:</span> <span className="font-medium">{industryLabel || '—'}</span></div>
            {subIndustryLabel && (
              <div><span className="text-muted-foreground">Sub-Industry:</span> <span className="font-medium">{subIndustryLabel}</span></div>
            )}
            {businessCategoryLabel && (
              <div className="flex flex-wrap items-center gap-1.5">
                <span className="text-muted-foreground">Business Category:</span>
                {businessCategoryCode && (
                  <Badge variant="brand" className="font-mono">
                    #{businessCategoryCode}
                  </Badge>
                )}
                <span className="font-medium">{businessCategoryLabel}</span>
                {businessCategoryRole === 'direct_b2c' && (
                  <Badge variant="info">Private / B2C</Badge>
                )}
                {businessCategoryRole === 'partner_influencer' && (
                  <Badge variant="brand">Partner / Specifier</Badge>
                )}
                {businessCategoryRole === 'indirect_contract' && (
                  <Badge variant="warning">Contract / Leasing</Badge>
                )}
              </div>
            )}
            <div className="flex flex-wrap items-center gap-x-4 gap-y-1">
              <span><span className="text-muted-foreground">Company Size:</span> <span className="font-medium">{companySizeLabel || '—'}</span></span>
              {yearEstablishedLabel && (
                <span><span className="text-muted-foreground">Est.:</span> <span className="font-medium">{yearEstablishedLabel}</span></span>
              )}
            </div>
            {(operationalScopeLabel || leadData.branch_count != null) && (
              <div className="flex flex-wrap items-center gap-x-4 gap-y-1">
                {operationalScopeLabel && (
                  <span><span className="text-muted-foreground">Operational Scope:</span> <span className="font-medium">{operationalScopeLabel}</span></span>
                )}
                {leadData.branch_count != null && (
                  <span><span className="text-muted-foreground">Branches / Sites:</span> <span className="font-medium">{toDisplayText(leadData.branch_count)}</span></span>
                )}
              </div>
            )}
            <div><span className="text-muted-foreground">Company Email:</span> <span className="font-medium">{toDisplayText(leadData.email) || '—'}</span></div>
            <div className="flex flex-wrap items-center gap-x-4 gap-y-1">
              <span><span className="text-muted-foreground">Company Phone:</span> <span className="font-medium">{toDisplayText(leadData.phone) || '—'}</span></span>
              {whatsappLabel && (
                <span><span className="text-muted-foreground">WhatsApp:</span> <span className="font-medium">{whatsappLabel}</span></span>
              )}
            </div>
            <div>
              <span className="text-muted-foreground">Website:</span>{' '}
              {toDisplayText(leadData.website) ? (
                <a href={toDisplayText(leadData.website)} target="_blank" rel="noreferrer" className="text-[var(--brand)] hover:underline inline-flex items-center gap-1">
                  {toDisplayText(leadData.website)} <ExternalLink className="h-3 w-3 inline" />
                </a>
              ) : '—'}
            </div>
            <div><span className="text-muted-foreground">Initial Product:</span> <span className="font-medium">{productLabel || '—'}</span></div>
            {toDisplayText(leadData.address) && (
              <div><span className="text-muted-foreground">Address:</span> <span className="font-medium">{toDisplayText(leadData.address)}</span></div>
            )}
            {certificationsLabel && (
              <div>
                <span className="text-muted-foreground">Certifications:</span>{' '}
                <span className="font-medium">{certificationsLabel}</span>
              </div>
            )}
          </div>
        </div>

        {/* Key Contacts */}
        <div className="rounded-lg border border-border bg-card p-6 flex flex-col justify-between">
          <div>
            <div className="mb-4 flex items-center justify-between">
              <div className="flex items-center gap-2">
                <User className="h-4 w-4 text-[var(--brand)]" />
                <h3 className="font-semibold">Key Contacts</h3>
              </div>
              <button
                onClick={() => setActiveTab('contacts')}
                className="text-xs text-[var(--brand)] hover:underline"
              >
                Manage all ({contacts.length}) →
              </button>
            </div>
            {contacts.length > 0 ? (
              <div className="space-y-3">
                {contacts.slice(0, 3).map((c: any) => (
                  <div key={c.id} className="flex items-start gap-3 rounded-lg bg-muted/20 p-3 text-sm">
                    <User className="mt-0.5 h-4 w-4 shrink-0 text-muted-foreground" />
                    <div className="min-w-0 flex-1">
                      <div className="flex items-center gap-1.5">
                        <p className="font-medium truncate">{c.name}</p>
                        {c.is_primary && <Star className="h-3 w-3 fill-[var(--status-warning)] text-[var(--status-warning)] shrink-0" />}
                      </div>
                      {c.title && <p className="text-xs text-muted-foreground truncate">{c.title}</p>}
                      <div className="mt-1 flex flex-wrap gap-x-3 gap-y-1 text-xs text-muted-foreground">
                        {c.email && <span>{c.email}</span>}
                        {c.phone && <span>{c.phone}</span>}
                      </div>
                    </div>
                  </div>
                ))}
                {contacts.length > 3 && (
                  <p className="text-xs text-muted-foreground text-center pt-1">+{contacts.length - 3} more contacts recorded</p>
                )}
              </div>
            ) : (
              <div className="py-8 text-center text-sm text-muted-foreground">
                <p className="mb-3">No contacts recorded yet</p>
                <Button
                  size="sm"
                  variant="outline"
                  onClick={() => {
                    setAddContactMode('manual');
                    setEnrichmentFeedback(null);
                    setShowAddContact(true);
                  }}
                >
                  <Plus className="h-3.5 w-3.5 mr-1" /> Add Contact
                </Button>
              </div>
            )}
          </div>
        </div>
      </div>

      {/* Row 1.5: Business Operations, Customer Story & Relational Office / Plant Locations */}
      <div className="rounded-lg border border-border bg-card p-6 space-y-5">
        <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between border-b border-border pb-3">
          <div className="flex items-center gap-2">
            <Layers className="h-4 w-4 text-[var(--brand)]" />
            <div>
              <h3 className="font-semibold">Business Operations & Multi-Site Footprint</h3>
              <p className="text-xs text-muted-foreground">
                Ringkasan narasi bisnis, struktur korporasi, kapabilitas operasional, serta daftar kantor pusat, cabang, dan pabrik.
              </p>
            </div>
          </div>
          <div className="flex flex-wrap items-center gap-2">
            <Button
              type="button"
              variant="outline"
              size="sm"
              className="h-8 text-xs gap-1.5"
              onClick={() => setShowAddSiteModal(true)}
            >
              <Plus className="h-3.5 w-3.5" />
              <span>Add Site / Branch</span>
            </Button>
            <Button
              type="button"
              variant="ghost"
              size="sm"
              className="h-8 text-xs text-[var(--brand)] gap-1"
              onClick={() => setActiveTab('intelligence')}
            >
              <Sparkles className="h-3.5 w-3.5" />
              <span>Full Presales Playbook →</span>
            </Button>
          </div>
        </div>

        {customerStoryText && (
          <div className="rounded-xl border border-border/60 bg-muted/15 p-4">
            <span className="text-[11px] font-semibold uppercase tracking-wider text-muted-foreground block mb-1">
              Customer Story & Business Summary
            </span>
            <p className="text-sm leading-relaxed text-foreground">
              {customerStoryText}
            </p>
          </div>
        )}

        {aiProfile && (coreProductText || specializationText || businessModelText || targetMarketText || corporateStructureText || manufacturingCapabilityText) && (
          <div className="grid gap-3 md:grid-cols-2 lg:grid-cols-4 text-xs">
            {(coreProductText || specializationText) && (
              <div className="rounded-xl border border-border/50 bg-muted/20 p-3.5 space-y-1">
                <span className="font-semibold uppercase tracking-wider text-muted-foreground block">
                  Core Product & Focus
                </span>
                <p className="font-medium text-foreground">{coreProductText || specializationText}</p>
                {coreProductText && specializationText && (
                  <p className="text-muted-foreground">{specializationText}</p>
                )}
              </div>
            )}
            {(businessModelText || targetMarketText) && (
              <div className="rounded-xl border border-border/50 bg-muted/20 p-3.5 space-y-1">
                <span className="font-semibold uppercase tracking-wider text-muted-foreground block">
                  Business Model & Market
                </span>
                {businessModelText && <p className="font-medium text-foreground">{businessModelText}</p>}
                {targetMarketText && <p className="text-muted-foreground">{targetMarketText}</p>}
              </div>
            )}
            {corporateStructureText && (
              <div className="rounded-xl border border-border/50 bg-muted/20 p-3.5 space-y-1">
                <span className="font-semibold uppercase tracking-wider text-muted-foreground block">
                  Corporate Structure
                </span>
                <p className="text-foreground leading-relaxed">{corporateStructureText}</p>
              </div>
            )}
            {manufacturingCapabilityText && (
              <div className="rounded-xl border border-border/50 bg-muted/20 p-3.5 space-y-1">
                <span className="font-semibold uppercase tracking-wider text-muted-foreground block">
                  Ops & Plant Capability
                </span>
                <p className="text-foreground leading-relaxed">{manufacturingCapabilityText}</p>
              </div>
            )}
          </div>
        )}

        {productBrands.length > 0 && (
          <div className="flex flex-wrap items-center gap-1.5">
            <span className="text-xs font-medium text-muted-foreground mr-1">Product Brands:</span>
            {productBrands.map((brandName, idx) => (
              <Badge key={idx} variant="brand">{brandName}</Badge>
            ))}
          </div>
        )}

        {/* Company News & Business Signals Shortcut Card */}
        <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3 rounded-xl border border-blue-500/20 bg-blue-500/5 p-3.5">
          <div className="flex items-center gap-2.5">
            <Newspaper className="h-4 w-4 text-blue-500 shrink-0" />
            <div>
              <p className="text-xs font-semibold text-foreground">Company News & Business Signals</p>
              <p className="text-[11px] text-muted-foreground">
                Lacak publikasi media, momentum bisnis, dan peluang penjualan terverifikasi untuk {leadData?.company_name}.
              </p>
            </div>
          </div>
          <Button
            size="sm"
            variant="outline"
            onClick={() => setActiveTab('news')}
            className="text-xs h-7.5 px-3 cursor-pointer shrink-0 border-blue-500/30 text-blue-600 dark:text-blue-400 hover:bg-blue-500/10"
          >
            Buka News & Signals ➔
          </Button>
        </div>

        {/* Relational Office, Branch & Plant Locations Table/Grid */}
        <div className="space-y-2.5">
          <div className="flex items-center justify-between">
            <span className="text-xs font-semibold uppercase tracking-wider text-muted-foreground flex items-center gap-1.5">
              <Factory className="h-3.5 w-3.5 text-[var(--brand)]" />
              <span>Office, Plant & Branch Locations ({relationalLocations.length})</span>
            </span>
          </div>

          {relationalLocations.length > 0 ? (
            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
              {relationalLocations.map((loc) => (
                <article
                  key={loc.id}
                  className="rounded-xl border border-border/60 bg-muted/15 p-3.5 flex flex-col justify-between gap-2 text-xs"
                >
                  <div className="space-y-1.5">
                    <div className="flex items-start justify-between gap-2">
                      <div className="flex flex-wrap items-center gap-1.5">
                        <Badge variant={loc.is_primary ? 'brand' : 'outline'}>
                          {loc.location_type || 'Site'}
                        </Badge>
                        {loc.source === 'ai_profiling' && (
                          <Badge variant="info">AI</Badge>
                        )}
                      </div>
                      <Button
                        type="button"
                        variant="ghost"
                        size="icon-sm"
                        onClick={() => setDeletingSite(loc)}
                        title="Hapus lokasi"
                      >
                        <Trash2 className="h-3.5 w-3.5 text-muted-foreground hover:text-[color:var(--danger)]" />
                      </Button>
                    </div>
                    {loc.label && (
                      <p className="font-semibold text-foreground">{loc.label}</p>
                    )}
                    {(loc.city || loc.province) && (
                      <p className="text-muted-foreground font-medium">
                        {[loc.city, loc.province, loc.country].filter(Boolean).join(', ')}
                      </p>
                    )}
                    {loc.address && (
                      <p className="text-muted-foreground leading-relaxed">{loc.address}</p>
                    )}
                  </div>
                </article>
              ))}
            </div>
          ) : (
            <div className="rounded-xl border border-dashed border-border bg-muted/10 px-4 py-5 text-center text-xs text-muted-foreground">
              Belum ada daftar lokasi cabang/pabrik tercatat. Jalankan <strong>AI Deep Profiling</strong> di tab Intelligence atau klik <strong>Add Site / Branch</strong> untuk menambahkannya.
            </div>
          )}
        </div>
      </div>

      {/* Row 2: Commercial & Deal Summary + Presales Solution Readiness */}
      <div className="grid gap-6 md:grid-cols-2">
        {/* Commercial & Deal Pipeline */}
        <div className="rounded-lg border border-border bg-card p-6">
          <div className="mb-4 flex items-center justify-between">
            <div className="flex items-center gap-2">
              <DollarSign className="h-4 w-4 text-[var(--status-success)]" />
              <h3 className="font-semibold">Commercial & Deal Pipeline</h3>
            </div>
            <button
              onClick={() => setActiveTab('orders')}
              className="text-xs text-[var(--brand)] hover:underline"
            >
              Orders & SOW →
            </button>
          </div>
          <div className="space-y-3 text-sm">
            <div className="flex items-center justify-between py-1 border-b border-border/40">
              <span className="text-muted-foreground">Est. Closing Value:</span>
              <span className="font-semibold text-foreground">
                {leadData.estimated_closing_amount != null
                  ? formatCurrency(Number(leadData.estimated_closing_amount))
                  : '—'}
              </span>
            </div>
            <div className="flex items-center justify-between py-1 border-b border-border/40">
              <span className="text-muted-foreground">Realized Revenue:</span>
              <span className="font-semibold text-[var(--status-success)]">
                {leadData.realized_closing_amount != null && Number(leadData.realized_closing_amount) > 0
                  ? formatCurrency(Number(leadData.realized_closing_amount))
                  : 'Rp 0'}
              </span>
            </div>
            <div className="flex items-center justify-between py-1 border-b border-border/40">
              <span className="text-muted-foreground">Target Close Date:</span>
              <span className="font-medium">
                {leadData.target_closing_date
                  ? new Date(leadData.target_closing_date).toLocaleDateString()
                  : 'Not set'}
              </span>
            </div>
            <div className="flex items-center justify-between py-1 border-b border-border/40">
              <span className="text-muted-foreground">Lead Age:</span>
              <span className="font-medium">
                {leadData.created_at
                  ? `${Math.floor((new Date().getTime() - new Date(leadData.created_at).getTime()) / (1000 * 60 * 60 * 24))} days active (since ${new Date(leadData.created_at).toLocaleDateString()})`
                  : '—'}
              </span>
            </div>
            <div className="flex items-center justify-between py-1">
              <span className="text-muted-foreground">Lead Channel:</span>
              <span className="font-medium capitalize">
                {leadData.sources?.[0]?.channel_type?.name || leadData.sources?.[0]?.source_type?.replace(/_/g, ' ') || 'Direct'}
              </span>
            </div>
          </div>
        </div>

        {/* Presales & Solution Readiness */}
        <div className="rounded-lg border border-border bg-card p-6 flex flex-col justify-between">
          <div>
            <div className="mb-4 flex items-center justify-between">
              <div className="flex items-center gap-2">
                <Target className="h-4 w-4 text-[var(--brand)]" />
                <h3 className="font-semibold">Presales & Solution Readiness</h3>
              </div>
              <button
                onClick={() => setActiveTab('discovery')}
                className="text-xs text-[var(--brand)] hover:underline"
              >
                Discovery Workspace →
              </button>
            </div>
            
            {leadData.discoveryRecord ? (
              <div className="space-y-4 text-sm">
                <div>
                  <div className="flex items-center justify-between mb-1.5">
                    <span className="text-xs font-medium text-muted-foreground">Discovery Completeness</span>
                    <span className="text-sm font-bold text-foreground">
                      {leadData.discoveryRecord.completeness_score}%
                    </span>
                  </div>
                  <div className="h-2 w-full rounded-full bg-muted overflow-hidden">
                    <div
                      className={`h-full rounded-full transition-all ${
                        leadData.discoveryRecord.completeness_score >= 80
                          ? 'bg-[var(--status-success)]'
                          : leadData.discoveryRecord.completeness_score >= 50
                          ? 'bg-[var(--status-warning)]'
                          : 'bg-primary'
                      }`}
                      style={{ width: `${Math.min(100, Math.max(0, leadData.discoveryRecord.completeness_score))}%` }}
                    />
                  </div>
                </div>

                <div className="flex items-center justify-between py-1 border-b border-border/40">
                  <span className="text-muted-foreground">Technical Readiness:</span>
                  <Badge variant={leadData.discoveryRecord.is_ready_for_solution_design ? 'success' : 'outline'}>
                    {leadData.discoveryRecord.is_ready_for_solution_design
                      ? 'Ready for Solution Design'
                      : 'Incomplete Requirements'}
                  </Badge>
                </div>

                <div className="grid grid-cols-3 gap-2 pt-1 text-center">
                  <div className="rounded-lg bg-muted/30 p-2">
                    <span className="block text-xs text-muted-foreground">Facts</span>
                    <span className="font-bold text-[var(--status-success)]">
                      {provCounts.confirmed ?? provCounts.fact ?? 0}
                    </span>
                  </div>
                  <div className="rounded-lg bg-muted/30 p-2">
                    <span className="block text-xs text-muted-foreground">Assumptions</span>
                    <span className="font-bold text-[var(--status-warning)]">
                      {provCounts.assumption ?? 0}
                    </span>
                  </div>
                  <div className="rounded-lg bg-muted/30 p-2">
                    <span className="block text-xs text-muted-foreground">AI Extracted</span>
                    <span className="font-bold text-[var(--status-info)]">
                      {provCounts.ai_suggested ?? provCounts.ai_extracted ?? 0}
                    </span>
                  </div>
                </div>
              </div>
            ) : (
              <div className="py-6 text-center text-sm text-muted-foreground space-y-3">
                <p>Discovery belum dimulai untuk lead ini.</p>
                <Button
                  size="sm"
                  variant="outline"
                  onClick={() => setActiveTab('discovery')}
                >
                  Buka Discovery Workspace
                </Button>
              </div>
            )}
          </div>
        </div>
      </div>

      {/* Row 3: Account Team & Recent Engagement */}
      <div className="grid gap-6 md:grid-cols-2">
        {/* Account & Delivery Team */}
        <div className="rounded-lg border border-border bg-card p-6">
          <div className="mb-4 flex items-center justify-between">
            <div className="flex items-center gap-2">
              <ShieldCheck className="h-4 w-4 text-[var(--brand)]" />
              <h3 className="font-semibold">Account & Delivery Team</h3>
            </div>
            <button
              onClick={() => setActiveTab('team')}
              className="text-xs text-[var(--brand)] hover:underline"
            >
              Team & Split →
            </button>
          </div>
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 text-sm">
            <div className="rounded-lg bg-muted/20 p-3 border border-border/40">
              <span className="block text-[11px] font-semibold uppercase tracking-wider text-muted-foreground">Sales Owner</span>
              <span className="font-medium text-foreground">{leadData.owner?.name || 'Unassigned'}</span>
            </div>
            <div className="rounded-lg bg-muted/20 p-3 border border-border/40">
              <span className="block text-[11px] font-semibold uppercase tracking-wider text-muted-foreground">Presales Architect</span>
              <span className="font-medium text-foreground">{leadData.presales_owner?.name || leadData.presalesOwner?.name || 'Unassigned'}</span>
            </div>
            <div className="rounded-lg bg-muted/20 p-3 border border-border/40">
              <span className="block text-[11px] font-semibold uppercase tracking-wider text-muted-foreground">Account Manager</span>
              <span className="font-medium text-foreground">{leadData.am_owner?.name || leadData.amOwner?.name || 'Unassigned'}</span>
            </div>
            <div className="rounded-lg bg-muted/20 p-3 border border-border/40">
              <span className="block text-[11px] font-semibold uppercase tracking-wider text-muted-foreground">Customer Success</span>
              <span className="font-medium text-foreground">{leadData.csm_owner?.name || leadData.csmOwner?.name || 'Unassigned'}</span>
            </div>
          </div>
        </div>

        {/* Recent Engagement & Next Action */}
        <div className="rounded-lg border border-border bg-card p-6 flex flex-col justify-between">
          <div>
            <div className="mb-4 flex items-center justify-between">
              <div className="flex items-center gap-2">
                <Activity className="h-4 w-4 text-[var(--status-info)]" />
                <h3 className="font-semibold">Recent Engagement & Follow-Up</h3>
              </div>
              <button
                onClick={() => setActiveTab('activities')}
                className="text-xs text-[var(--brand)] hover:underline"
              >
                History ({progressData.total_activities ?? 0}) →
              </button>
            </div>

            <div className="space-y-3 text-sm">
              {/* Latest Activity */}
              <div>
                <span className="text-xs font-semibold text-muted-foreground uppercase tracking-wider block mb-1">Latest Activity</span>
                {activitiesList.length > 0 ? (
                  <div className="rounded-lg bg-muted/20 p-3 border border-border/40">
                    <div className="flex items-center justify-between mb-1">
                      <Badge variant="outline" className="text-[11px] font-medium">
                        {activitiesList[0].activity_type}
                      </Badge>
                      <span className="text-xs text-muted-foreground">
                        {activitiesList[0].activity_date
                          ? new Date(activitiesList[0].activity_date).toLocaleDateString()
                          : ''}
                      </span>
                    </div>
                    <p className="text-xs text-foreground line-clamp-2">
                      {activitiesList[0].description || 'No description recorded'}
                    </p>
                  </div>
                ) : (
                  <p className="text-xs text-muted-foreground">Belum ada aktivitas yang dicatat.</p>
                )}
              </div>

              {/* Next Scheduled Follow-up */}
              <div className="pt-1">
                <span className="text-xs font-semibold text-muted-foreground uppercase tracking-wider block mb-1">Next Follow-Up</span>
                <div className={`rounded-lg p-3 border ${
                  progressData.next_follow_up?.is_overdue
                    ? 'border-[var(--status-danger)]/40 bg-[color-mix(in_oklch,var(--status-danger)_10%,transparent)]'
                    : 'border-border/40 bg-muted/20'
                }`}>
                  <div className="flex items-center justify-between">
                    <span className="text-xs font-medium">
                      {progressData.next_follow_up?.due_date
                        ? new Date(progressData.next_follow_up.due_date).toLocaleDateString()
                        : 'No scheduled follow-up'}
                    </span>
                    {progressData.next_follow_up?.is_overdue && (
                      <Badge variant="danger" className="text-[10px] uppercase font-bold">Overdue</Badge>
                    )}
                  </div>
                  {progressData.next_follow_up?.purpose && (
                    <p className="mt-1 text-xs text-muted-foreground truncate" title={progressData.next_follow_up.purpose}>
                      {progressData.next_follow_up.purpose}
                    </p>
                  )}
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>

      {/* Row 4: Corporate Hierarchy + Location */}
      <div className="grid gap-6 md:grid-cols-2">
        {/* Group Company */}
        <div className="rounded-lg border border-border bg-card p-6">
          <div className="mb-4 flex items-center justify-between">
            <div className="flex items-center gap-2">
              <Building2 className="h-4 w-4 text-[var(--brand)]" />
              <h3 className="font-semibold">Group Company</h3>
            </div>
            <Button variant="ghost" size="icon-sm" onClick={openEditCompanyInfo} title="Edit lead information">
              <Pencil className="h-3.5 w-3.5" />
            </Button>
          </div>
          <div className="space-y-4 text-sm">
            {/* Parent company */}
            <div>
              <p className="mb-2 text-xs font-medium uppercase tracking-wider text-muted-foreground">Parent Company</p>
              {leadData.parent_lead ? (
                <Link
                  href={`/leads/${leadData.parent_lead.id}`}
                  className="flex items-center gap-2 rounded-lg border border-[var(--brand)]/30 bg-[color-mix(in_oklch,var(--brand)_6%,transparent)] px-3 py-2 transition-colors hover:bg-[color-mix(in_oklch,var(--brand)_10%,transparent)]"
                >
                  <Building2 className="h-4 w-4 shrink-0 text-[var(--brand)]" />
                  <span className="font-medium text-[var(--brand)]">{leadData.parent_lead.company_name}</span>
                  <ExternalLink className="ml-auto h-3 w-3 text-[var(--brand)]/60" />
                </Link>
              ) : (
                <p className="text-muted-foreground">— Standalone company —</p>
              )}
            </div>

            {/* Subsidiaries */}
            {leadData.subsidiaries && leadData.subsidiaries.length > 0 && (
              <div>
                <p className="mb-2 text-xs font-medium uppercase tracking-wider text-muted-foreground">
                  Subsidiaries ({leadData.subsidiaries.length})
                </p>
                <div className="space-y-1.5">
                  {leadData.subsidiaries.map((sub: any) => (
                    <Link
                      key={sub.id}
                      href={`/leads/${sub.id}`}
                      className="flex items-center gap-2 rounded-lg border border-border px-3 py-2 text-sm transition-colors hover:border-[var(--brand)]/30 hover:bg-muted/30"
                    >
                      <CornerDownRight className="h-3.5 w-3.5 shrink-0 text-muted-foreground" />
                      <span className="flex-1 font-medium">{sub.company_name}</span>
                      {sub.qualification_status && (
                        <span className={`rounded-full px-1.5 py-0.5 text-[10px] font-semibold ${
                          sub.qualification_status === 'eligible' ? 'bg-[color-mix(in_oklch,var(--status-success)_15%,transparent)] text-[var(--status-success)]' :
                          sub.qualification_status === 'potential' ? 'bg-[color-mix(in_oklch,var(--status-warning)_15%,transparent)] text-[var(--status-warning)]' :
                          'bg-muted text-muted-foreground'
                        }`}>
                          {sub.qualification_status.replace(/_/g, ' ')}
                        </span>
                      )}
                    </Link>
                  ))}
                </div>
              </div>
            )}

            {!leadData.parent_lead && (!leadData.subsidiaries || leadData.subsidiaries.length === 0) && (
              <p className="text-xs text-muted-foreground">
                No group company relationship set. Use the edit button to link this lead to a parent company.
              </p>
            )}
          </div>
        </div>

        {/* Location */}
        <div className="rounded-lg border border-border bg-card p-6">
          <div className="mb-4 flex items-center justify-between">
            <div className="flex items-center gap-2">
              <MapPin className="h-4 w-4 text-[var(--brand)]" />
              <h3 className="font-semibold">Location</h3>
            </div>
            {leadData.address && (
              <a
                href={`https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(
                  leadData.lat && leadData.lng
                    ? `${leadData.lat},${leadData.lng}`
                    : leadData.address
                )}`}
                target="_blank"
                rel="noreferrer"
                className="flex items-center gap-1 text-xs text-[var(--brand)] hover:underline"
              >
                <ExternalLink className="h-3 w-3" />
                Open Maps
              </a>
            )}
          </div>
          {leadData.address ? (
            <div>
              <p className="mb-3 flex items-start gap-2 text-sm text-muted-foreground">
                <MapPin className="mt-0.5 h-4 w-4 shrink-0 text-[var(--brand)]" />
                {leadData.address}
              </p>
              {mapsEnabled && mapsApiKey ? (
                <div className="h-[240px] overflow-hidden rounded-xl border border-border bg-[color:var(--surface-subtle)] relative">
                  {mapCenter ? (
                    <APIProvider apiKey={mapsApiKey}>
                      <Map
                        key={mapColorScheme}
                        mapId={process.env.NEXT_PUBLIC_GOOGLE_MAPS_MAP_ID ?? "DEMO_MAP_ID"}
                        colorScheme={mapColorScheme}
                        styles={mapStyles}
                        center={mapCenter}
                        defaultCenter={mapCenter}
                        defaultZoom={15}
                        gestureHandling="cooperative"
                        disableDefaultUI={true}
                      >
                        <AdvancedMarker position={mapCenter}>
                          <div className="flex h-9 w-9 items-center justify-center rounded-full border-2 border-background bg-[color:var(--brand)] text-white shadow-lg">
                            <MapPin className="h-4 w-4" />
                          </div>
                        </AdvancedMarker>
                      </Map>
                    </APIProvider>
                  ) : (
                    <div className="flex h-full items-center justify-center p-6 text-center text-sm text-muted-foreground">
                      {geocodeFeedback || "Loading map..."}
                    </div>
                  )}
                </div>
              ) : (
                <div className="flex h-[180px] items-center justify-center rounded-xl border border-border bg-[color:var(--surface-subtle)] p-6 text-center text-sm text-muted-foreground">
                  Maps preview is unavailable. Click Open Maps to view location externally.
                </div>
              )}
              {(leadData.lat != null || leadData.lng != null || mapCenter != null) && (
                <p className="mt-2 text-xs text-muted-foreground">
                  Coordinates: {leadData.lat != null ? leadData.lat : mapCenter?.lat.toFixed(6)}, {leadData.lng != null ? leadData.lng : mapCenter?.lng.toFixed(6)}
                </p>
              )}
            </div>
          ) : (
            <div className="py-12 text-center text-sm text-muted-foreground">
              <p className="mb-2">No physical address recorded</p>
              <Button variant="outline" size="sm" onClick={openEditCompanyInfo}>
                <Plus className="h-3.5 w-3.5 mr-1" /> Add Address
              </Button>
            </div>
          )}
        </div>
      </div>

      {/* Add Relational Office / Plant Location Modal */}
      <Modal
        open={showAddSiteModal}
        onOpenChange={setShowAddSiteModal}
        title="Add Office, Plant, or Branch Location"
        description="Tambahkan lokasi kantor pusat, cabang, pabrik, atau gudang ke daftar lokasi perusahaan ini."
        size="md"
        footer={
          <>
            <Button variant="outline" onClick={() => setShowAddSiteModal(false)}>
              Cancel
            </Button>
            <Button
              onClick={() => addSiteMutation.mutate()}
              disabled={addSiteMutation.isPending || (!siteForm.city.trim() && !siteForm.address.trim() && !siteForm.label.trim())}
            >
              {addSiteMutation.isPending && <Loader2 className="h-4 w-4 animate-spin mr-1.5" />}
              Save Location
            </Button>
          </>
        }
      >
        <div className="space-y-4">
          <div className="grid gap-3 sm:grid-cols-2">
            <div>
              <label className="mb-1.5 block text-xs font-medium text-muted-foreground">Location Type</label>
              <Select
                value={siteForm.location_type}
                onChange={(e) => setSiteForm((f) => ({ ...f, location_type: e.target.value }))}
              >
                <option value="Headquarters">Headquarters (Kantor Pusat)</option>
                <option value="Branch / Site">Branch Office (Cabang)</option>
                <option value="Plant / Factory">Plant / Factory (Pabrik)</option>
                <option value="Warehouse">Warehouse / Distribution Center</option>
                <option value="Representative Office">Representative Office</option>
              </Select>
            </div>
            <div>
              <label className="mb-1.5 block text-xs font-medium text-muted-foreground">Site Label / Name</label>
              <Input
                value={siteForm.label}
                onChange={(e) => setSiteForm((f) => ({ ...f, label: e.target.value }))}
                placeholder="e.g. Pabrik Cikampek"
              />
            </div>
          </div>
          <div className="grid gap-3 sm:grid-cols-2">
            <div>
              <label className="mb-1.5 block text-xs font-medium text-muted-foreground">City</label>
              <Input
                value={siteForm.city}
                onChange={(e) => setSiteForm((f) => ({ ...f, city: e.target.value }))}
                placeholder="e.g. Karawang"
              />
            </div>
            <div>
              <label className="mb-1.5 block text-xs font-medium text-muted-foreground">Province</label>
              <Input
                value={siteForm.province}
                onChange={(e) => setSiteForm((f) => ({ ...f, province: e.target.value }))}
                placeholder="e.g. Jawa Barat"
              />
            </div>
          </div>
          <div>
            <label className="mb-1.5 block text-xs font-medium text-muted-foreground">Full Address</label>
            <Input
              value={siteForm.address}
              onChange={(e) => setSiteForm((f) => ({ ...f, address: e.target.value }))}
              placeholder="Kawasan Industri Indotaisei Blok ..."
            />
          </div>
          <label className="flex items-center gap-2 text-xs font-medium text-foreground cursor-pointer">
            <input
              type="checkbox"
              checked={siteForm.is_primary}
              onChange={(e) => setSiteForm((f) => ({ ...f, is_primary: e.target.checked }))}
              className="rounded border-border"
            />
            <span>Set as Primary Location (HQ)</span>
          </label>
        </div>
      </Modal>

      {/* Delete Location Confirmation Modal */}
      <Modal
        open={Boolean(deletingSite)}
        onOpenChange={(open) => !open && setDeletingSite(null)}
        title="Hapus Lokasi Kantor / Cabang?"
        description={`Lokasi "${deletingSite?.label || deletingSite?.city || deletingSite?.location_type || 'Site'}" akan dihapus dari daftar cabang perusahaan ini.`}
        size="sm"
        footer={
          <>
            <Button variant="outline" onClick={() => setDeletingSite(null)}>
              Batal
            </Button>
            <Button
              variant="destructive"
              onClick={() => deletingSite && deleteSiteMutation.mutate(deletingSite.id)}
              disabled={deleteSiteMutation.isPending}
            >
              {deleteSiteMutation.isPending && <Loader2 className="h-4 w-4 animate-spin mr-1.5" />}
              Hapus Lokasi
            </Button>
          </>
        }
      >
        <p className="text-sm text-muted-foreground">
          Tindakan ini hanya menghapus entri lokasi terkait dan tidak menghapus data utama Lead.
        </p>
      </Modal>
    </div>
  );
}
