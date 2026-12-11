import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Plus, ShieldCheck, X, Globe, Monitor, LockKeyhole, Info, Check, Save, Network } from 'lucide-react'
import { Button, DirtyFormGuard, ErrorState, Field, PageHeader, Skeleton, Modal } from '../../ui'
import { ApiError, apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import './security.css'
import type { WorkspacePage } from '../../workspace-types'

interface Policy { enabled: boolean; addresses: string[]; revision: number; current_ip: string }
const endpoint = '/api/v1/security/ip-allowlist'
const queryKey = ['security', 'ip-allowlist']

function Security() {
  const query = useQuery({ queryKey, queryFn: async ({ signal }) => (await apiRequest<Policy>(endpoint, { signal })).data })
  if (query.isPending) return <Skeleton label="Loading IP allowlist" />
  if (query.isError) return <ErrorState message={query.error.message} retry={() => void query.refetch()} />
  return <PolicyEditor key={query.data.revision} saved={query.data} reload={() => void query.refetch()} />
}

function PolicyEditor({ saved, reload }: { saved: Policy; reload: () => void }) {
  const { notify } = useWorkspace()
  const cache = useQueryClient()
  const [addresses, setAddresses] = useState(saved.addresses)
  const [enabled, setEnabled] = useState(saved.enabled)
  const [input, setInput] = useState('')
  const [problem, setProblem] = useState('')
  const [removing, setRemoving] = useState<string | null>(null)
  const dirty = enabled !== saved.enabled || JSON.stringify(addresses) !== JSON.stringify(saved.addresses)
  const missingSelf = enabled && !addresses.includes(saved.current_ip)
  const save = useMutation({
    mutationFn: async () => (await apiRequest<Policy>(endpoint, {
      method: 'PUT', body: JSON.stringify({ enabled, addresses, expected_revision: saved.revision }),
    })).data,
    onSuccess: policy => { cache.setQueryData(queryKey, policy); notify('IP access policy saved') },
  })

  function add(value: string) {
    const address = value.trim()
    if (!address) return
    let valid = /^(?:0|[1-9]\d{0,2})(?:\.(?:0|[1-9]\d{0,2})){3}$/.test(address)
      && address.split('.').every(octet => Number(octet) <= 255)
    if (address.includes(':') && /^[a-fA-F0-9:.]+$/.test(address)) {
      try { new URL('http://[' + address + ']/'); valid = true } catch { valid = false }
    }
    if (!valid) { setProblem('Enter one IPv4 or IPv6 address, without a port or subnet mask.'); return }
    if (addresses.includes(address)) { setProblem('That address is already listed.'); return }
    if (addresses.length >= 128) { setProblem('You can save up to 128 addresses.'); return }
    setAddresses([...addresses, address])
    setInput('')
    setProblem('')
    save.reset()
  }

  return <div className="page-stack security-page">
    <DirtyFormGuard dirty={dirty || !!input} />
    {removing !== null && <Modal title="Remove IP address?" onClose={() => setRemoving(null)}>
      <div className="space-y-4">
        <p>Remove <strong className="font-mono break-all">{removing}</strong> from your allowed addresses?</p>
        <p className="text-sm">This change takes effect after you click Save changes. If restrictions are enabled, this address will no longer have access.</p>
        <div className="flex justify-end gap-2">
          <Button autoFocus onClick={() => setRemoving(null)}>Cancel</Button>
          <Button variant="danger" disabled={save.isPending} onClick={() => {
            setAddresses(current => current.filter(ip => ip !== removing))
            setProblem('')
            save.reset()
            setRemoving(null)
          }}>Remove IP</Button>
        </div>
      </div>
    </Modal>}
    <PageHeader title="Security" description="Manage trusted networks and control access to your workspace.">
      <span className="security-save-state" role="status">{dirty ? 'Unsaved changes' : 'All changes saved'}</span>
      <Button variant="primary" disabled={!dirty || !!input.trim() || missingSelf || save.isPending}
        onClick={() => save.mutate()}><Save size={16}/>{save.isPending ? 'Saving…' : 'Save changes'}</Button>
    </PageHeader>
    <div className="security-layout">
      <div className="security-main">
        <section className="panel security-card" aria-labelledby="addresses-title">
          <div className="security-card-heading"><span className="security-icon"><Network size={20}/></span>
            <div><h2 id="addresses-title">Allowed addresses <span className="security-count">{addresses.length}</span></h2><p>Your trusted office, VPN and integration addresses.</p></div>
            <span className="security-capacity">{addresses.length} / 128</span>
          </div>
          <label className="security-inline-policy">
            <span>Restrict access to listed IPs</span>
            <input className="security-switch" type="checkbox" role="switch" checked={enabled} disabled={save.isPending}
              onChange={e => { setEnabled(e.target.checked); save.reset() }} />
          </label>
          {missingSelf && <div className="security-warning" role="status"><Info size={18}/><span>Add your current IP before saving to keep access to your account.</span></div>}
          <form className="security-add-form" onSubmit={e => { e.preventDefault(); add(input) }}>
            <Field label="IPv4 or IPv6 address"><input aria-label="IPv4 or IPv6 address" aria-invalid={!!problem} aria-describedby="ip-input-help" value={input} maxLength={45} spellCheck={false}
              autoComplete="off" placeholder="e.g. 203.0.113.10" disabled={save.isPending}
              onChange={e => { setInput(e.target.value); setProblem('') }} /></Field>
            <Button type="submit" variant="primary" disabled={!input.trim() || save.isPending}><Plus size={16}/>Add IP</Button>
          </form>
          <p id="ip-input-help" className="security-input-help">Enter a single address without a port or subnet mask.</p>
          {problem && <p className="security-validation" role="alert">{problem}</p>}
          {addresses.length ? <ul className="security-addresses">{addresses.map(address =>
            <li key={address}>
              <span className="security-address-icon"><Globe size={18}/></span>
              <div className="security-address-detail"><code>{address}</code><small>{address.includes(':') ? 'IPv6 address' : 'IPv4 address'}{address === saved.current_ip ? ' · Your current IP' : ''}</small></div>
              <Button variant="quiet" aria-label={'Remove '+address} disabled={save.isPending}
                onClick={() => setRemoving(address)}><X size={15}/><span>Remove</span></Button>
            </li>)}</ul> : <div className="security-empty"><span className="security-empty-icon"><Globe size={27}/></span><h3>No trusted addresses yet</h3><p>Add your current IP or an office / VPN address<br/>to start building your allowlist.</p></div>}
      {save.isError && (save.error instanceof ApiError && save.error.status === 409
        ? <ErrorState message="Another administrator updated the policy. Reload the saved list before editing again." retry={reload} />
        : <ErrorState message={save.error instanceof ApiError ? save.error.fields.addresses ?? save.error.message : save.error.message} />)}
        </section>
        <div className="security-footer"><LockKeyhole size={14}/><span>Changes take effect after you save. Existing sessions follow the updated policy on their next request.</span></div>
      </div>
      <aside className="security-aside" aria-label="Connection details and guidance">
        <section className="panel security-card security-connection">
          <span className="security-icon"><Monitor size={21}/></span>
          <h2>Your connection</h2><p>Current IP address</p><code className="security-current-ip">{saved.current_ip}</code>
          <span className="security-connection-state">{addresses.includes(saved.current_ip) ? <><Check size={14}/>Included in your list</> : 'Not in your allowlist'}</span>
          <Button disabled={save.isPending || addresses.includes(saved.current_ip)} onClick={() => add(saved.current_ip)}>
            {addresses.includes(saved.current_ip) ? <Check size={16}/> : <Plus size={16}/>}{addresses.includes(saved.current_ip) ? 'IP added' : 'Allow my IP'}
          </Button>
          <small>Keep this address on the list before enabling restrictions.</small>
        </section>
        <section className="panel security-card security-guide"><h2><ShieldCheck size={18}/>Before you enable</h2>
          <ol><li><span>1</span><p>Add your current IP to keep your own access.</p></li><li><span>2</span><p>Include public IPs for your office, VPN and API integrations.</p></li><li><span>3</span><p>Turn on restrictions and save your changes.</p></li></ol>
        </section>
      </aside>
    </div>
  </div>
}

export default [{ path: '/security', title: 'Security', group: 'Access', permission: 'security.manage',
  icon: ShieldCheck, Component: Security }] satisfies WorkspacePage[]
