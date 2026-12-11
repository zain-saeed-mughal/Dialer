import { useEffect, useMemo, useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { Area, AreaChart, CartesianGrid, Cell, Pie, PieChart, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts'
import {
  AlertTriangle, ArrowDown, ArrowDownLeft, ArrowUp, ArrowUpRight, BarChart3, CheckCheck, Clock3, Headphones,
  Megaphone, Phone, PhoneIncoming, PhoneOutgoing, PhoneOff, Users,
} from 'lucide-react'
import { apiRequest } from './workspace-api'
import { loadLocalProbes } from './local-api'
import { useWorkspace } from './workspace-context'
import { EmptyState, ErrorState, PageHeader, Skeleton } from './ui'
import { useMonitoringStream, type StreamState } from './modules/monitoring/useMonitoringStream'
import type { LiveReport } from './modules/monitoring/ReportPanels'
import './dashboard-live.css'
import { DateFilter } from './DateFilter'
import { todayChoice, windowUrl, presetNames, type DateChoice } from './date-range'
import { readDirectory } from './modules/organizations/directory'

export interface OrganizationOverview {
  organization: { id: number; name: string }
  retention_reviews_due: number | null
  observed_at: string
  metrics: {
    range_calls: number | null
    range_inbound: number | null
    range_outbound: number | null
    range_answered: number | null
    range_talk_seconds: number | null
    calls_today: number | null
    inbound_today: number | null
    outbound_today: number | null
    calls_this_month: number | null
    average_talk_seconds: number | null
    agents: number | null
  }
  call_history: { day: string; count: number }[] | null
  timezone: string
}

/** Only used while the WebSocket is down; a connected socket pushes every change. */
const FALLBACK_MS = 30000
const pct = (n: number, d: number) => (d > 0 ? Math.round((n / d) * 1000) / 10 : null)
const fmtPct = (v: number | null) => (v === null ? '—' : v.toFixed(1) + '%')
const clock = (s: number) => Math.floor(s / 60) + ':' + String(Math.floor(s % 60)).padStart(2, '0')
const hhmm = (iso: string) => new Date(iso).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', hour12: false })
const initials = (name: string) => name.split(/\s+/).filter(Boolean).slice(0, 2).map((w) => w[0]!.toUpperCase()).join('')

/* ---------- KPI cards ---------- */

type Tone = 'blue' | 'sky' | 'yellow' | 'green' | 'red' | 'violet'

function StatCard(props: {
  label: string; value: string; icon: React.ReactNode; tone: Tone; note: string
  delta?: { text: string; dir: 'up' | 'down' | 'none'; good: boolean }; alert?: boolean
}) {
  return (
    <div className="stat-card" data-alert={props.alert || undefined}>
      <div className="stat-top">
        <div className="stat-text">
          <span className="stat-label">{props.label}</span>
          <strong className="stat-value">{props.value}</strong>
        </div>
        <span className="stat-icon" data-tone={props.alert ? 'red' : props.tone} aria-hidden="true">{props.icon}</span>
      </div>
      <div className="stat-foot" title={props.note}>
        {props.delta && (
          <span className="delta" data-good={props.delta.good}>
            {props.delta.dir === 'down' ? <ArrowDown size={13} /> : props.delta.dir === 'up' ? <ArrowUp size={13} /> : null}
            {props.delta.text}
          </span>
        )}
        <span className="delta-note">{props.note}</span>
      </div>
    </div>
  )
}

/* ---------- Panels ---------- */

function Panel(props: { title: string; action?: React.ReactNode; legend?: React.ReactNode; className?: string; children: React.ReactNode }) {
  return (
    <section className={'rd-panel ' + (props.className ?? '')}>
      <header>
        <h2>{props.title}</h2>
        {props.legend}
        {props.action}
      </header>
      {props.children}
    </section>
  )
}

type Sample = LiveReport['samples'][number]

function ChartTip({ active, payload, label }: { active?: boolean; payload?: { dataKey: string; value: number; color: string; name: string }[]; label?: string }) {
  if (!active || !payload?.length) return null
  return (
    <div className="chart-tip">
      <strong>{label}</strong>
      {payload.map((p) => <div key={p.dataKey}><i style={{ background: p.color }} />{p.name}<b>{p.value}</b></div>)}
    </div>
  )
}

const series = [
  { key: 'channels', name: 'Lines in use', color: 'var(--chart-a)' },
  { key: 'attempts', name: 'Attempts', color: 'var(--chart-b)' },
  { key: 'answered', name: 'Answered', color: 'var(--chart-c)' },
] as const

function ChartLegend() {
  return <div className="chart-legend">{series.map((s) => <span key={s.key}><i style={{ background: s.color }} />{s.name}</span>)}</div>
}

function ActivityChart({ samples }: { samples: Sample[] }) {
  const data = samples.map((s) => ({ time: hhmm(s.at), channels: s.channels, attempts: s.attempts, answered: s.answered }))
  if (data.length < 2) return <EmptyState title="Waiting for live samples">The chart fills in as calls are observed.</EmptyState>
  const peak = Math.max(...samples.map((s) => s.channels))
  const attempts = samples.reduce((n, s) => n + s.attempts, 0)
  const answered = samples.reduce((n, s) => n + s.answered, 0)
  return (
    <div className="activity">
      <div className="activity-stats">
        <div><span><i style={{ background: 'var(--chart-a)' }} />Peak lines in use</span><strong>{peak}</strong></div>
        <div><span><i style={{ background: 'var(--chart-b)' }} />Attempts</span><strong>{attempts}</strong></div>
        <div><span><i style={{ background: 'var(--chart-c)' }} />Answered</span><strong>{answered}<small>{fmtPct(pct(answered, attempts))}</small></strong></div>
      </div>
      <div className="activity-chart" role="img" aria-label="Live call activity over time">
        <ResponsiveContainer width="100%" height={230}>
          <AreaChart data={data} margin={{ top: 8, right: 6, left: -18, bottom: 0 }}>
            <defs>
              {series.map((s) => (
                <linearGradient key={s.key} id={'grad-' + s.key} x1="0" y1="0" x2="0" y2="1">
                  <stop offset="0%" stopColor={s.color} stopOpacity={0.28} />
                  <stop offset="100%" stopColor={s.color} stopOpacity={0} />
                </linearGradient>
              ))}
            </defs>
            <CartesianGrid vertical={false} stroke="var(--line)" strokeDasharray="4 4" />
            <XAxis dataKey="time" tickLine={false} axisLine={false} tickMargin={10} minTickGap={24} tick={{ fill: 'var(--quiet)', fontSize: 12 }} />
            <YAxis allowDecimals={false} tickLine={false} axisLine={false} width={40} tick={{ fill: 'var(--quiet)', fontSize: 12 }} />
            <Tooltip content={<ChartTip />} cursor={{ stroke: 'var(--control-line)', strokeDasharray: '4 4' }} />
            {series.map((s) => (
              <Area key={s.key} type="monotone" dataKey={s.key} name={s.name} stroke={s.color} strokeWidth={2.2}
                fill={`url(#grad-${s.key})`} dot={false} activeDot={{ r: 4, strokeWidth: 2, stroke: 'var(--surface)' }} isAnimationActive={false} />
            ))}
          </AreaChart>
        </ResponsiveContainer>
      </div>
    </div>
  )
}

function isOnline(agent: LiveReport['agents'][number]) {
  return ['Ready', 'On call', 'Paused', 'Wrap-up'].includes(agent.state)
}

const agentStates = [
  { state: 'Ready', color: 'var(--good)' },
  { state: 'On call', color: 'var(--chart-a)' },
  { state: 'Wrap-up', color: 'var(--chart-b)' },
  { state: 'Paused', color: 'var(--chart-c)' },
  { state: 'Offline', color: 'var(--bar-muted)' },
  { state: 'Unconfirmed', color: 'var(--quiet)' },
]

function AgentChart({ agents }: { agents: LiveReport['agents'] }) {
  const counts = useMemo(() => agentStates.map((s) => ({ ...s, value: agents.filter((a) => (s.state === 'Unconfirmed' ? !isOnline(a) && a.state !== 'Offline' : a.state === s.state)).length })), [agents])
  if (!agents.length) return <EmptyState title="No agents signed in">Agents appear here once they sign in to a campaign.</EmptyState>
  const online = agents.filter(isOnline).length
  const shown = counts.filter((c) => c.value)
  return (
    <div className="agent-chart">
      <div className="agent-donut" role="img" aria-label={shown.map((c) => `${c.value} ${c.state}`).join(', ')}>
        <ResponsiveContainer width="100%" height="100%">
          <PieChart>
            <Pie data={shown} dataKey="value" nameKey="state" innerRadius="70%" outerRadius="100%" paddingAngle={shown.length > 1 ? 3 : 0}
              cornerRadius={4} stroke="none" startAngle={90} endAngle={-270} isAnimationActive={false}>
              {shown.map((c) => <Cell key={c.state} fill={c.color} />)}
            </Pie>
          </PieChart>
        </ResponsiveContainer>
        <div className="agent-donut-label"><strong>{online}<span>/{agents.length}</span></strong><small>online</small></div>
      </div>
      <ul className="agent-bars">
        {counts.map((c) => (
          <li key={c.state} data-empty={c.value === 0 || undefined}>
            <div><span><i style={{ background: c.color }} />{c.state}</span><b>{c.value}</b></div>
            <div className="agent-bar"><span style={{ width: (c.value / agents.length) * 100 + '%', background: c.color }} /></div>
          </li>
        ))}
      </ul>
    </div>
  )
}

const callPill: Record<string, string> = { Connected: 'good', Waiting: 'warn', Dialing: 'info', Ended: 'muted' }
const hangupLabel: Record<string, string> = { agent: 'Agent', customer: 'Customer', system: 'System' }
const hangupTone: Record<string, string> = { agent: 'info', customer: 'warn', system: 'muted' }

type Row = {
  key: string; direction: string; state: string; agent: string | null; campaign: string | null
  customer: string | null; hungUpBy: string | null; seconds: number; live: boolean
}

/** Calls in progress first, then calls that ended in the last 15 minutes with the party that hung up. */
function CallsTable({ calls, recent, snapshotAt }: { calls: LiveReport['calls']; recent: LiveReport['recent_calls']; snapshotAt: number }) {
  const [now, setNow] = useState(Date.now)
  useEffect(() => {
    if (!calls.length) return
    const timer = setInterval(() => setNow(Date.now()), 1000)
    return () => clearInterval(timer)
  }, [calls.length])
  const elapsed = Math.max(0, Math.floor((now - snapshotAt) / 1000))
  const rows: Row[] = [
    ...[...calls].sort((a, b) => b.seconds - a.seconds).map((c) => ({
      key: 'live-' + c.id, direction: c.direction, state: c.state, agent: c.agent, campaign: c.campaign,
      customer: c.customer_number, hungUpBy: null, seconds: c.seconds + elapsed, live: true,
    })),
    ...recent.map((c) => ({
      key: 'ended-' + c.id, direction: c.direction, state: 'Ended', agent: c.agent, campaign: c.campaign,
      customer: c.customer_number, hungUpBy: c.hung_up_by, seconds: c.seconds, live: false,
    })),
  ].slice(0, 10)
  if (!rows.length) return <div className="calls-empty"><EmptyState title="No calls in the last 15 minutes">Calls appear here while they ring, connect or wait, and stay for 15 minutes after they end.</EmptyState></div>
  return (
    <div className="calls-scroll">
      <table className="calls-table">
        <thead><tr><th>Customer number</th><th>Agent name</th><th>Campaign</th><th>Direction</th><th>Status</th><th>Duration</th><th>Hung up by</th></tr></thead>
        <tbody>
          {rows.map((c) => (
            <tr key={c.key} data-ended={!c.live || undefined}>
              <td className="strong mono-num">{c.customer ?? <span className="muted">—</span>}</td>
              <td>{c.agent ? <span className="who"><span className="who-avatar">{initials(c.agent)}</span>{c.agent}</span> : <span className="muted">Not reported</span>}</td>
              <td>{c.campaign ?? <span className="muted">—</span>}</td>
              <td><span className="dir" data-dir={c.direction}>{c.direction === 'inbound' ? <ArrowDownLeft size={14} /> : <ArrowUpRight size={14} />}{c.direction}</span></td>
              <td><span className="pill" data-state={callPill[c.state] ?? 'muted'}>{c.state}</span></td>
              <td className="strong">{clock(c.seconds)}</td>
              <td>{c.live ? <span className="muted">In progress</span>
                : c.hungUpBy ? <span className="pill" data-state={hangupTone[c.hungUpBy] ?? 'muted'}>{hangupLabel[c.hungUpBy] ?? c.hungUpBy}</span>
                : <span className="muted">Not reported</span>}</td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  )
}

/* ---------- Page ---------- */

export function LiveDashboard() {
  const { orgId, directoryState, refreshOrganizations, session } = useWorkspace()
  const can = (p: string) => !!session?.permissions.includes(p)
  const canMonitor = !!orgId && can('monitoring.read')
  const [selection, setSelection] = useState<{org: number | null; campaign: string}>({org: null, campaign: ''})
  const campaign = selection.org === orgId ? selection.campaign : ''
  const [date, setDate] = useState<DateChoice>(todayChoice)
  const valid = date.preset !== 'custom' || Boolean(date.from && date.to && date.from <= date.to)
  const rangeLabel = date.preset === 'custom' ? date.from + ' – ' + date.to : presetNames[date.preset]
  const viewerZone = Intl.DateTimeFormat().resolvedOptions().timeZone
  const base = '/api/v1/organizations/' + orgId
  const overviewUrl = (valid ? windowUrl(base + '/overview', date) : base + '/overview') + (campaign ? '&campaign=' + encodeURIComponent(campaign) : '')
  const campaigns = useQuery({queryKey: ['dashboard-campaigns', orgId], enabled: !!orgId && can('campaigns.read'),
    queryFn: ({signal}) => readDirectory<{id: number; name: string}>(base + '/campaigns', signal)})
  const cache = useQueryClient()
  const overviewKey = ['org', orgId, 'overview', overviewUrl] as const
  const liveKey = ['dashboard-live', session?.id, orgId, campaign] as const
  // Server push: the socket says something changed, then only the affected data is fetched again.
  const stream: StreamState = useMonitoringStream(() => {
    void cache.invalidateQueries({ queryKey: liveKey, exact: true })
    void cache.invalidateQueries({ queryKey: overviewKey, exact: true })
  }, { enabled: canMonitor })
  const socketLive = stream === 'live'
  const overview = useQuery({
    queryKey: overviewKey,
    enabled: orgId !== null && valid,
    refetchInterval: canMonitor && !socketLive ? FALLBACK_MS : false,
    queryFn: ({ signal }) => apiRequest<OrganizationOverview>(overviewUrl, { signal }),
  })
  const live = useQuery({
    queryKey: liveKey,
    enabled: canMonitor,
    refetchInterval: socketLive ? false : FALLBACK_MS,
    queryFn: ({ signal }) => apiRequest<LiveReport>(base + '/monitoring/report?source=workspace' + (campaign ? '&campaign=' + campaign : ''), { signal }).then((r) => r.data),
  })
  const probes = useQuery({ queryKey: ['foundation', 'dashboard-probes'], queryFn: ({ signal }) => loadLocalProbes(signal), staleTime: 60000 })

  const o = overview.data?.data
  const r = live.data
  const healthy = (p?: { status?: number } | { problem: string }) => !!p && !('problem' in p) && p.status === 200
  const api = healthy(probes.data?.health), deps = healthy(probes.data?.readiness)

  const count = (state: string) => (r ? r.calls.filter((c) => c.state === state).length : 0)
  const active = r ? r.calls.length : null
  const online = r ? r.agents.filter(isOnline).length : null
  const ready = r ? r.agents.filter((a) => a.state === 'Ready').length : 0
  const onCall = r ? r.agents.filter((a) => a.state === 'On call').length : 0
  const answerRate = o && o.metrics.range_answered !== null && o.metrics.range_calls !== null ? pct(o.metrics.range_answered, o.metrics.range_calls) : null
  const dropRate = r && r.abandoned !== null ? pct(r.abandoned, r.attempts) : null
  const monitoringNote = !canMonitor ? 'Monitoring access needed' : live.isError ? 'Snapshot unavailable' : 'Loading snapshot'
  const samples = r?.samples ?? []

  const prevCh = samples.at(-2)?.channels, lastCh = samples.at(-1)?.channels
  const chDelta = prevCh !== undefined && lastCh !== undefined ? lastCh - prevCh : null

  return (
    <div className="dash">
      <PageHeader title="Dashboard" description={o ? o.organization.name + ' · ' + o.timezone : undefined}>
        {canMonitor && (
          <span className="live-status" data-state={socketLive ? 'live' : stream === 'connecting' ? 'connecting' : 'error'} aria-live="polite"
            title={socketLive ? 'Connected to the live stream. Changes appear as they happen.' : 'Live stream unavailable. Data refreshes every 30 seconds until it reconnects.'}>
            <i />{socketLive ? 'Live' : stream === 'connecting' ? 'Connecting…' : stream === 'denied' ? 'Stream access denied · 30s refresh' : stream === 'unavailable' ? 'Snapshot · 30s refresh' : 'Reconnecting · 30s refresh'}
          </span>
        )}
        {can('reports.read') && <Link className="dash-btn" to="/admin/reports"><BarChart3 size={15} aria-hidden="true" />Reports</Link>}
        {canMonitor && <Link className="dash-btn dash-btn-live" to="/admin/monitoring"><span className="rec-dot" aria-hidden="true" />Live monitoring</Link>}
      </PageHeader>

      <div className="dashboard-filters" role="group" aria-label="Dashboard filters">
        <label className="select-wrap"><span className="sr-only">Campaign</span>
          <select aria-label="Campaign" value={campaign} disabled={!orgId || !can('campaigns.read') || campaigns.isPending}
            onChange={e => setSelection({org:orgId,campaign:e.target.value})}>
            <option value="">All campaigns</option>
            {(campaigns.data ?? []).map(c => <option key={c.id} value={String(c.id)}>{c.name}</option>)}
          </select>
        </label>
        <DateFilter value={date} onChange={setDate} options={['today','yesterday','this-week','last-week','this-month','1m','custom']} />
      </div>
      <p className="dashboard-filter-note">Call totals and answer rate: {rangeLabel} · {viewerZone}. Live calls follow the campaign; agents show the current workspace. Unassigned calls appear under All campaigns.</p>
      {campaigns.isError && <ErrorState message="Campaigns could not be loaded." retry={() => void campaigns.refetch()} />}
      {!valid ? <p role="alert">Choose a valid start and end date.</p> : directoryState === 'error' ? (
        <ErrorState message="Organization memberships could not be loaded." retry={() => void refreshOrganizations()} />
      ) : !orgId && directoryState === 'loading' ? (
        <Skeleton label="Loading memberships" />
      ) : !orgId ? (
        <section className="rd-panel"><EmptyState title="Select an organization">The dashboard shows the organization you are a member of.</EmptyState></section>
      ) : overview.isLoading ? (
        <Skeleton />
      ) : overview.isError || !o ? (
        <ErrorState message="The organization overview could not be loaded." retry={() => void overview.refetch()} />
      ) : (
        <>
          <section className="stat-grid" aria-label="Key metrics">
            <StatCard icon={<Phone size={15} />} tone="blue" label="Active calls" value={active === null ? '—' : String(active)}
              delta={chDelta === null || chDelta === 0 ? undefined : { text: String(Math.abs(chDelta)), dir: chDelta < 0 ? 'down' : 'up', good: chDelta > 0 }}
              note={r ? `${count('Waiting')} waiting, ${count('Connected')} connected` : monitoringNote} />
            <StatCard icon={<Headphones size={15} />} tone="sky" label="Agents online · workspace" value={online === null ? '—' : `${online} / ${r?.agents.length ?? 0}`}
              note={r ? `${ready} ready, ${onCall} on a call` : monitoringNote} />
            <StatCard icon={<PhoneIncoming size={15} />} tone="yellow" label={date.preset === 'today' ? 'Calls today' : 'Total calls'} value={o.metrics.range_calls?.toLocaleString() ?? '—'}

              note={rangeLabel} />
            <StatCard icon={<PhoneIncoming size={15} />} tone="sky" label="Inbound calls" value={o.metrics.range_inbound?.toLocaleString() ?? '—'}
              note={rangeLabel} />
            <StatCard icon={<PhoneOutgoing size={15} />} tone="violet" label="Outbound calls" value={o.metrics.range_outbound?.toLocaleString() ?? '—'}
              note={rangeLabel} />
            <StatCard icon={<CheckCheck size={15} />} tone="green" label="Answer rate" value={fmtPct(answerRate)}
              note={o.metrics.range_answered === null ? 'Call access needed' : `${o.metrics.range_answered} of ${o.metrics.range_calls} calls answered`} />
            <StatCard icon={<PhoneOff size={15} />} tone="violet" label="Live drop rate" value={fmtPct(dropRate)} alert={dropRate !== null && dropRate > 5}
              delta={dropRate === null ? undefined : { text: dropRate > 5 ? 'Over 5%' : 'On target', dir: dropRate > 5 ? 'up' : 'none', good: dropRate <= 5 }}
              note={r && r.abandoned !== null ? `${r.abandoned} abandoned` : 'Not reported'} />
            <StatCard icon={<Clock3 size={15} />} tone="blue" label="Avg talk time" value={o.metrics.range_talk_seconds === null ? '—' : clock(o.metrics.range_talk_seconds)}
              note={"Answered calls · " + rangeLabel} />
          </section>

          {live.isError && <ErrorState message={r ? "Live data could not be refreshed. Showing the last snapshot." : "Live data could not be loaded."} retry={() => void live.refetch()} />}
          {o.retention_reviews_due ? (
            <Link className="dash-alert" to="/admin/compliance"><AlertTriangle size={16} aria-hidden="true" />{o.retention_reviews_due} consent records are due for retention review</Link>
          ) : null}

          <Panel title="Live calls" className="rd-calls" legend={r ? <span className="panel-note">{r.calls.length} in progress, {r.recent_calls?.length ?? 0} ended in the last 15 minutes</span> : undefined}
            action={can('calls.read') ? <Link className="panel-chip panel-chip-link" to="/admin/call-history">Call history</Link> : undefined}>
            {r ? <CallsTable calls={r.calls} recent={r.recent_calls ?? []} snapshotAt={live.dataUpdatedAt} /> : canMonitor ? (live.isLoading ? <Skeleton label="Loading calls" /> : <EmptyState title="Call snapshot unavailable" />) : <EmptyState title="Monitoring access required">Ask an administrator for monitoring access to see live calls.</EmptyState>}
          </Panel>

          <div className="rd-bottom">
            <Panel title="Live activity" className="rd-activity" legend={<ChartLegend />}
              action={<span className="panel-chip">{samples.length ? `Last ${samples.length} samples` : 'Live samples'}</span>}>
              {canMonitor ? (live.isLoading ? <Skeleton /> : <ActivityChart samples={samples} />) : <EmptyState title="Monitoring access required" />}
            </Panel>
            <Panel title="Agent status" className="rd-agents"
              action={can('agents.read') ? <Link className="panel-icon" to="/admin/agents" aria-label="Manage agents" title="Manage agents"><Users size={15} /></Link> : undefined}>
              {r ? <AgentChart agents={r.agents} /> : <EmptyState title={canMonitor ? (live.isError ? 'Agent snapshot unavailable' : 'Loading agents') : 'Monitoring access required'} />}
            </Panel>
          </div>

          <footer className="dash-foot">
            <span data-ok={api}><i />API {api ? 'healthy' : 'unavailable'}</span>
            <span data-ok={deps}><i />Dependencies {deps ? 'ready' : 'degraded'}</span>
            <Link to="/admin/foundation">System health</Link>
          </footer>
        </>
      )}
    </div>
  )
}
