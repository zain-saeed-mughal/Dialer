import { useEffect, useRef, useState, type FormEvent } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { AudioLines, Delete, Grid3x3, Mic, MicOff, Pause, Phone, PhoneForwarded, PhoneIncoming, PhoneOff, CircleDot, Users, PhoneOutgoing, Play, RefreshCw, Volume2, VolumeX } from 'lucide-react'
import { Link } from 'react-router-dom'
import { Button, DirtyFormGuard, ErrorState, Field, PageHeader, Skeleton, Status } from '../../ui'
import { DataTable } from '../../DataTable'
import { todayChoice, windowUrl, type DateChoice } from '../../date-range'
import { ApiError, apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import { readDirectory } from '../organizations/directory'
import { useBrowserPhone, type BrowserPhoneDetails } from './browserPhone'
import { extensionProfilesUrl, useExtensionInventory } from './UserExtension'
import { agentPortalPath, type AgentAction, type AgentState, type DialerPermission } from '../agents/agent-permissions'
import './softphone.css'

type Outcome = 'completed' | 'missed' | 'declined' | 'cancelled' | 'busy' | 'no_answer'
type Direction = 'inbound' | 'outbound'
type Phase = 'idle' | 'dialing' | 'ringing' | 'incoming' | 'connected' | 'wrapup'
type PhoneNumber = { number: string; display: string; label: string; kind: 'inbound' | 'extension'; routes_to: string }
type PhoneLine = { id: number; name: string; number: string }
type ActiveCall = {
  ref: string; direction: Direction; number: string; startedAt: string; answeredAt: number | null
  outcome: Outcome | null; duration: number; transferredTo: string | null
}
type SavedCall = {
  id: number; direction: Direction; number: string; extension: string | null; outcome: Outcome; duration_seconds: number
  disposition_label: string | null; notes: string | null; transferred_to: string | null; started_at: string
}

const NUMBER = /^(\+?[0-9*#]{1,24}|ext_[A-Za-z0-9_]{1,32})$/
const keys: [string, string][] = [['1', ''], ['2', 'ABC'], ['3', 'DEF'], ['4', 'GHI'], ['5', 'JKL'], ['6', 'MNO'], ['7', 'PQRS'], ['8', 'TUV'], ['9', 'WXYZ'], ['*', ''], ['0', '+'], ['#', '']]
const tones: Record<string, [number, number]> = {
  '1': [697, 1209], '2': [697, 1336], '3': [697, 1477], '4': [770, 1209], '5': [770, 1336], '6': [770, 1477],
  '7': [852, 1209], '8': [852, 1336], '9': [852, 1477], '*': [941, 1209], '0': [941, 1336], '#': [941, 1477],
}
const outcomes: Record<Outcome, string> = { completed: 'Completed', missed: 'Missed', declined: 'Declined', cancelled: 'Cancelled', busy: 'Busy', no_answer: 'No answer' }
const clock = (seconds: number) => String(Math.floor(seconds / 60)).padStart(2, '0') + ':' + String(seconds % 60).padStart(2, '0')
const stamp = () => new Date().toISOString().slice(0, 19) + 'Z'

// Local tones only: generated in this browser and never sent anywhere.
function useTones(enabled: boolean) {
  const context = useRef<AudioContext | null>(null)
  useEffect(() => () => { void context.current?.close() }, [])
  return (frequencies: number[], milliseconds: number) => {
    if (!enabled || typeof AudioContext === 'undefined') return
    const audio = (context.current ??= new AudioContext())
    void audio.resume()
    const gain = audio.createGain()
    gain.gain.value = 0.04
    gain.connect(audio.destination)
    for (const frequency of frequencies) {
      const oscillator = audio.createOscillator()
      oscillator.frequency.value = frequency
      oscillator.connect(gain)
      oscillator.start()
      oscillator.stop(audio.currentTime + milliseconds / 1000)
    }
  }
}

/** A searchable list of extensions: type a number or a name to narrow it down, then pick one. */
function ExtensionPicker({ options, value, onChange }: { options: { number: string; name: string }[]; value: string; onChange: (number: string) => void }) {
  const [query, setQuery] = useState('')
  const needle = query.trim().toLowerCase()
  const shown = options.filter((option) => (option.number + ' ' + option.name).toLowerCase().includes(needle))
  return (
    <div className="phone-picker">
      <input role="searchbox" aria-label="Search extensions" placeholder="Search extension or name" value={query} onChange={(e) => setQuery(e.target.value)} />
      <ul role="listbox" aria-label="Extensions">
        {shown.map((option) => (
          <li key={option.number} role="option" aria-selected={value === option.number}>
            <button type="button" aria-pressed={value === option.number} onClick={() => onChange(option.number)}>
              <b>{option.number}</b> · {option.name}
            </button>
          </li>
        ))}
        {shown.length === 0 && <li className="text-muted">No extension matches.</li>}
      </ul>
    </div>
  )
}

function MicrophoneCheck({ muted, live = false }: { muted: boolean; live?: boolean }) {
  const [stream, setStream] = useState<MediaStream | null>(null)
  const [level, setLevel] = useState(0)
  const [problem, setProblem] = useState('')
  useEffect(() => {
    if (!stream) return
    const audio = new AudioContext()
    const analyser = audio.createAnalyser()
    audio.createMediaStreamSource(stream).connect(analyser)
    const data = new Uint8Array(analyser.fftSize)
    const timer = window.setInterval(() => {
      analyser.getByteTimeDomainData(data)
      setLevel(Math.min(100, Math.max(...data.map((value) => Math.abs(value - 128))) * 2))
    }, 100)
    return () => {
      window.clearInterval(timer)
      stream.getTracks().forEach((track) => track.stop())
      void audio.close()
    }
  }, [stream])
  async function toggle() {
    setProblem('')
    if (stream) return setStream(null)
    try {
      setStream(await navigator.mediaDevices.getUserMedia({ audio: true }))
    } catch {
      setProblem('The microphone is unavailable or permission was denied.')
    }
  }
  return (
    <div className="phone-mic">
      <Button onClick={() => void toggle()}><Mic />{stream ? 'Stop microphone test' : 'Test microphone'}</Button>
      {stream && <meter aria-label="Microphone level" min={0} max={100} value={muted ? 0 : level} />}
      <small>{problem || (live ? 'The level is measured on this computer. This is a live call: your voice is sent to the other person unless you mute.' : 'The level is measured on this computer. Audio is not recorded or transmitted.')}</small>
    </div>
  )
}

export function Softphone({ agent }: { agent?: AgentState } = {}) {
  const { orgId } = useWorkspace()
  return orgId ? <Phoneset key={orgId} org={orgId} agent={agent} /> : <Skeleton />
}

function Phoneset({ org, agent }: { org: number; agent?: AgentState }) {
  const { session, notify } = useWorkspace()
  const cache = useQueryClient()
  const base = '/api/v1/organizations/' + org + '/softphone'
  const allows = (permission: DialerPermission) => !agent || agent.permissions.includes(permission)
  const canReadHistory = allows('call_history')
  const canDispatch = !agent && session?.permissions.includes('agents.read') === true
  const canUseBrowserPhone = !agent && session?.role !== 'agent'
  const assignment = useQuery({
    queryKey: ['softphone', org, session?.id],
    queryFn: ({ signal }) => apiRequest<{ extension: PhoneLine | null; paused: boolean; can_pause: boolean; dids: PhoneNumber[]; caller_id: string }>(base + '/extension', { signal }),
  })
  const extension = assignment.data?.data.extension
  const workspaceWide = !agent && session?.role === 'super_admin'
  const inventory = useExtensionInventory(workspaceWide ? null : org, !agent)
  const choices = useQuery({
    queryKey: ['softphone-lines', org, session?.id], enabled: workspaceWide,
    queryFn: ({ signal }) => readDirectory<PhoneLine>(base + '/extensions', signal),
  })
  const currentId = workspaceWide ? extension?.id : inventory.ownAssignmentId
  const lines = workspaceWide ? (choices.data ?? []).map(line => ({ ...line, reason: '' })) : inventory.profiles.map(line => ({
    id: line.id, name: line.name, number: String(line.fields.number ?? line.fields.asset_code),
    reason: line.fields.softphone !== 'Yes' || line.fields.status !== 'Active' || !line.fields.number ? 'Unavailable'
      : line.fields.assigned_user_id != null && line.id !== currentId ? 'Assigned' : '',
  }))
  lines.sort((a,b) => a.number.localeCompare(b.number, undefined, { numeric: true }))
  const choicesReady = workspaceWide ? choices.isSuccess : inventory.allowed && !inventory.pending && !inventory.failed
  const [selection, setSelection] = useState<{ extension_id: number; previous_id: number | null } | null>(null)
  const selected = lines.find(line => line.id === selection?.extension_id)
  const paused = agent?.paused ?? assignment.data?.data.paused
  const controls = useMutation({
    mutationFn: async (change: { paused: boolean } | { extension_id: number; previous_id: number | null }) => {
      await apiRequest(base + ('paused' in change ? '/presence' : '/extension'), { method: 'PUT', body: JSON.stringify(change) })
    },
    onSuccess: (_, change) => {
      if ('extension_id' in change) { setSelection(null); notify('Softphone extension updated') }
    },
    onSettled: async (_, __, change) => {
      await Promise.all([
        cache.invalidateQueries({queryKey: ['softphone', org]}),
        cache.invalidateQueries({queryKey: ['agent-portal', org]}),
        ...('extension_id' in change ? [cache.invalidateQueries({queryKey: ['register', extensionProfilesUrl(org)]})] : []),
      ])
    },
  })
  // The numbers shown on the phone: an agent sees what is assigned to their extension, a super admin every inbound number.
  const numbers = assignment.data?.data.dids ?? []
  const outbound = assignment.data?.data.caller_id ?? ''
  const inboundNumbers = numbers.filter(item => item.kind === 'inbound')
  const pickNumber = useMutation({
    mutationFn: (number: string) => apiRequest(base + '/caller-id', { method: 'PUT', body: JSON.stringify({ number }) }),
    onSuccess: () => notify('Outbound number updated'),
    onSettled: () => cache.invalidateQueries({ queryKey: ['softphone', org] }),
  })
  const ready = assignment.isSuccess && paused === false
  const changingControls = controls.isPending || selection !== null
  const canDial = allows('manual_dial') && ready
  const canReceive = allows('inbound_calls') && ready
  const [historyDate, setHistoryDate] = useState<DateChoice>(todayChoice)
  const historyUrl = windowUrl(base + '/calls', historyDate)
  const history = useQuery({
    queryKey: ['softphone-calls', org, session?.id, historyUrl],
    queryFn: ({ signal }) => readDirectory<SavedCall>(historyUrl, signal),
    enabled: canReadHistory,
  })
  const [phase, setPhase] = useState<Phase>('idle')
  const [number, setNumber] = useState('')
  const [call, setCall] = useState<ActiveCall | null>(null)
  const [muted, setMuted] = useState(false)
  const [held, setHeld] = useState(false)
  const [panel, setPanel] = useState<'none' | 'keypad' | 'transfer'>('none')
  const [sent, setSent] = useState('')
  const [transfer, setTransfer] = useState('')
  const [transferMode, setTransferMode] = useState<'blind' | 'warm' | 'queue'>('blind')
  // Warm transfer: consult another extension while the customer waits, then join all three and leave.
  const [warm, setWarm] = useState<'none' | 'consulting' | 'conference'>('none')
  const [warmWith, setWarmWith] = useState('')
  const [recording, setRecording] = useState<'recording' | 'paused'>('recording')
  const [recordingOn, setRecordingOn] = useState(false)
  const customerAnswered = useRef(false)
  const directionRef = useRef<Direction>('outbound')
  const transferRef = useRef<string | null>(null)
  // Server time of the dial request: only call state recorded after it belongs to this call.
  const [dialedAt, setDialedAt] = useState('')
  const [sound, setSound] = useState(true)
  // Background-noise suppression on the microphone. On unless the agent turned it off on this computer.
  const [noise, setNoise] = useState(() => { try { return localStorage.getItem('softphone.noise') !== 'off' } catch { return true } })
  const [seconds, setSeconds] = useState(0)
  const [disposition, setDisposition] = useState('')
  const wrapupChoices = useQuery({
    queryKey: ['softphone-dispositions', org, session?.id, session?.role, allows('callback_disposition')],
    queryFn: ({ signal }) => readDirectory<{id: number; label: string; campaign_name: string | null}>(base + '/dispositions', signal),
    enabled: phase === 'wrapup',
    staleTime: 0,
  })
  const [notes, setNotes] = useState('')
  const [saving, setSaving] = useState(false)
  const [requestingAction, setRequestingAction] = useState(false)
  const [error, setError] = useState('')
  const [liveNote, setLiveNote] = useState('')
  // Live mode: the screen follows the real call through the browser phone instead of the rehearsal timers.
  const [liveMode, setLiveMode] = useState(false)
  const liveRef = useRef(false)
  const webrtc = useQuery({
    queryKey: ['softphone-webrtc', org, session?.id, extension?.number],
    queryFn: ({ signal }) => apiRequest<BrowserPhoneDetails>(base + '/webrtc', { signal }),
    enabled: canUseBrowserPhone && !!extension && paused === false,
    gcTime: 0,
  })
  const phoneDetails = webrtc.data?.data
  const browser = useBrowserPhone(canUseBrowserPhone && !paused && phoneDetails?.extension === extension?.number ? phoneDetails : undefined, {
    onAnswered: () => {
      if (!liveRef.current) return
      if (directionRef.current === 'inbound') {
        customerAnswered.current = true
        setCall((current) => current && { ...current, answeredAt: Date.now() })
        setSeconds(0); setPhase('connected'); setLiveNote('')
        return
      }
      // Our own leg is up. The customer is only being called: no timer until they pick up.
      setPhase('ringing')
      setLiveNote('Calling the customer. The timer starts when they pick up.')
    },
    onEnded: () => {
      if (!liveRef.current) return
      liveRef.current = false; setLiveMode(false)
      const answered = customerAnswered.current
      finish(answered ? 'completed' : directionRef.current === 'inbound' ? 'missed' : 'cancelled', transferRef.current)
    },
  }, noise)
  // The call server tells us when the customer really answers.
  const progress = useQuery({
    queryKey: ['softphone-live', org, dialedAt],
    queryFn: ({ signal }) => apiRequest<{ state: string; connected_seconds: number | null; recording?: boolean }>(base + '/live?since=' + encodeURIComponent(dialedAt), { signal }),
    enabled: liveMode && directionRef.current === 'outbound' && (phase === 'ringing' || phase === 'connected') && dialedAt !== '',
    refetchInterval: phase === 'ringing' ? 1000 : 4000, gcTime: 0, retry: false,
  })
  const recordingFlag = progress.data?.data.recording
  useEffect(() => { if (recordingFlag !== undefined && phase === 'connected') setRecordingOn(recordingFlag) }, [recordingFlag, phase])
  const consult = useQuery({
    queryKey: ['softphone-warm', org, warmWith],
    queryFn: ({ signal }) => apiRequest<{ state: string; consult_joined: boolean }>(base + '/warm-transfer', { signal }),
    enabled: warm === 'consulting', refetchInterval: 1000, gcTime: 0, retry: false,
  })
  const consultJoined = consult.data?.data.consult_joined === true
  const silentSince = useRef(0)
  useEffect(() => {
    if (!liveMode || phase !== 'ringing') { silentSince.current = 0; return }
    const live = progress.data?.data
    if (live?.state === 'connected') {
      const elapsed = live.connected_seconds ?? 0
      customerAnswered.current = true
      browser.listen(true)
      setCall((current) => current && { ...current, answeredAt: Date.now() - elapsed * 1000 })
      setSeconds(elapsed); setPhase('connected'); setLiveNote('')
    } else if (live?.state === 'none' || progress.isError) {
      // The call server reports nothing at all (its call tracker is off): fall back to treating the call as answered.
      silentSince.current ||= Date.now()
      if (Date.now() - silentSince.current > 15_000) {
        customerAnswered.current = true
        browser.listen(true)
        setCall((current) => current && { ...current, answeredAt: Date.now() })
        setSeconds(0); setPhase('connected'); setLiveNote('Call progress is not being reported, so the timer started when the line connected.')
      }
    } else silentSince.current = 0
  }, [progress.data, progress.dataUpdatedAt, progress.isError, liveMode, phase]) // eslint-disable-line react-hooks/exhaustive-deps
  // A call that rings this extension (a customer on our number, or a transfer) is offered for answer or decline.
  const incomingFrom = browser.incoming?.from
  useEffect(() => {
    if (!incomingFrom || phase !== 'idle') return
    liveRef.current = true; setLiveMode(true)
    start('inbound', incomingFrom, true)
  }, [incomingFrom, phase]) // eslint-disable-line react-hooks/exhaustive-deps
  const targets = useQuery({
    queryKey: ['softphone-targets', org],
    queryFn: ({ signal }) => apiRequest<{ extensions: { number: string; name: string }[]; queues: { id: string; name: string }[] }>(base + '/transfer-targets', { signal }),
    enabled: phase === 'connected' && panel === 'transfer' && (canDispatch || canUseBrowserPhone),
  })
  const play = useTones(sound)

  function reset() {
    setPhase('idle'); setCall(null); setMuted(false); setHeld(false); setPanel('none'); setSent(''); setWarm('none'); setWarmWith(''); setTransferMode('blind'); setRecording('recording'); setRecordingOn(false)
    setTransfer(''); setSeconds(0); setDisposition(''); setNotes(''); setError('')
  }
  function start(direction: Direction, target: string, live = false) {
    reset()
    directionRef.current = direction; customerAnswered.current = false; transferRef.current = null
    if (!live) { liveRef.current = false; setLiveMode(false) }
    setCall({ ref: crypto.randomUUID(), direction, number: target, startedAt: stamp(), answeredAt: null, outcome: null, duration: 0, transferredTo: null })
    setPhase(direction === 'outbound' ? 'dialing' : 'incoming')
  }
  function finish(outcome: Outcome, transferredTo: string | null = null) {
    setCall((current) => current && {
      ...current, outcome, transferredTo,
      duration: outcome === 'completed' && current.answeredAt ? Math.round((Date.now() - current.answeredAt) / 1000) : 0,
    })
    setPhase('wrapup'); setPanel('none')
  }
  function answer() {
    if (liveRef.current) { browser.answerIncoming(); return }
    setCall((current) => current && { ...current, answeredAt: Date.now() })
    setSeconds(0); setPhase('connected')
  }
  async function authorized(action: AgentAction, perform: () => void) {
    if (!agent) {
      perform()
      return
    }
    if (requestingAction) return
    setRequestingAction(true)
    setError('')
    try {
      await apiRequest(agentPortalPath(org) + '/actions', { method: 'POST', body: JSON.stringify({ action }) })
      perform()
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : 'The phone action could not be authorized.')
      void cache.invalidateQueries({ queryKey: ['agent-portal', org] })
    } finally {
      setRequestingAction(false)
    }
  }
  function submit(event: FormEvent) {
    event.preventDefault()
    if (!canDial || changingControls) return
    const target = number.trim()
    if (!NUMBER.test(target)) return setError('Enter digits (up to 24, with optional +, * or #) or an ext_ reference.')
    void authorized('manual_dial', () => {
      start('outbound', target)
      const goLive = canDispatch && browser.state === 'ready' && /^\+?[0-9]{7,20}$/.test(target)
      liveRef.current = goLive
      setLiveMode(goLive)
      if (goLive) browser.expectCall()
      if (canDispatch && extension) void placeLiveCall(target)
    })
  }
  // Ask the server to place the real call. The rehearsal screen keeps running either way, and the note says what really happened.
  async function placeLiveCall(target: string) {
    if (!/^\+?[0-9]{7,20}$/.test(target)) return setLiveNote('Simulation only: live calls need a full phone number.')
    setLiveNote('Contacting the call server…')
    try {
      const result = await apiRequest<{ mode: string; dispatched: boolean; extension: string; recorded_at: string; eligibility: { reason: string } }>(base + '/dial', {
        method: 'POST', body: JSON.stringify({ destination: target, expected_extension: extension?.number }),
      })
      const data = result.data
      setDialedAt(new Date(new Date(data.recorded_at).getTime() - 2000).toISOString())
      if (!data.dispatched) { liveRef.current = false; setLiveMode(false) }
      setLiveNote(data.dispatched
        ? (liveRef.current
          ? 'Live call started. Your browser phone is connecting…'
          : 'Live call started: extension ' + data.extension + ' rings first. Answer it, then the customer is dialed.')
        : 'Simulation only: no real call was placed (' + data.eligibility.reason.replace(/_/g, ' ') + (data.mode === 'live' ? '' : '; live calling is off or this number is not on the lab list') + ').')
    } catch (e) {
      liveRef.current = false; setLiveMode(false)
      setLiveNote(e instanceof Error ? e.message : 'The live call could not be started.')
    }
  }
  async function submitTransfer() {
    if (!NUMBER.test(transfer)) return
    const target = transfer
    if (!liveRef.current) { void authorized('transfer', () => finish('completed', target)); return }
    setRequestingAction(true); setError('')
    try {
      if (transferMode === 'warm') {
        const started = await apiRequest<{ dispatched: boolean }>(base + '/warm-transfer', { method: 'POST', body: JSON.stringify({ extension: target }) })
        if (started.data.dispatched) {
          setWarm('consulting'); setWarmWith(target); setPanel('none')
          setLiveNote('Calling ' + target + '. The customer is on hold until you join the three of you or cancel.')
        } else setError('The call server did not start the consult, so the call stays with you.')
        return
      }
      const result = await apiRequest<{ dispatched: boolean }>(base + '/transfer', { method: 'POST', body: JSON.stringify({ extension: target }) })
      if (result.data.dispatched) {
        transferRef.current = target; setPanel('none')
        setLiveNote('Transferring to ' + target + '. This call ends here once they are connected.')
      } else setError('The call server did not move the call, so it stays with you.')
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : 'The call could not be transferred.')
    } finally {
      setRequestingAction(false)
    }
  }
  async function toggleHold() {
    const next = !held
    if (!liveRef.current) { setHeld(next); return }
    setRequestingAction(true); setError('')
    const accepted = await browser.hold(next)
    if (accepted) {
      setHeld(next)
      try {
        await apiRequest('/api/v1/organizations/' + org + '/softphone/' + (next ? 'hold' : 'unhold'), {
          method: 'POST',
          body: '{}',
        })
      } catch (error) {
        setError(error instanceof Error ? error.message : 'The provider could not record the hold state.')
      }
    } else setError('The call server did not accept the ' + (next ? 'hold' : 'resume') + ' request.')
    setRequestingAction(false)
  }
  async function toggleRecording() {
    const action = recording === 'paused' ? 'resume' : 'pause'
    setRequestingAction(true); setError('')
    try {
      const result = await apiRequest<{ recording: string }>(base + '/recording', { method: 'POST', body: JSON.stringify({ action }) })
      if (result.data.recording === 'paused' || result.data.recording === 'recording') setRecording(result.data.recording)
      else setError('The recording could not be changed because the call is not being recorded.')
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : 'The recording could not be changed.')
    } finally {
      setRequestingAction(false)
    }
  }
  async function warmStep(step: 'merge' | 'cancel') {
    setRequestingAction(true); setError('')
    try {
      await apiRequest(base + '/warm-transfer/' + step, { method: 'POST', body: '{}' })
      if (step === 'merge') {
        transferRef.current = warmWith
        setWarm('conference'); setLiveNote('Three-way call. You can leave: ' + warmWith + ' and the customer stay connected.')
      } else {
        setWarm('none'); setWarmWith(''); setLiveNote('The consult was cancelled. You are back with the customer.')
      }
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : 'The warm transfer step failed.')
    } finally {
      setRequestingAction(false)
    }
  }
  async function submitQueue() {
    const queue = targets.data?.data.queues[0]
    if (!queue) return
    setRequestingAction(true); setError('')
    try {
      const result = await apiRequest<{ dispatched: boolean }>(base + '/queue-transfer', { method: 'POST', body: JSON.stringify({ queue: queue.id }) })
      if (result.data.dispatched) {
        transferRef.current = queue.name; setPanel('none')
        setLiveNote('The customer is moved to the ' + queue.name + '. They wait there until an agent who is not on another call is free.')
      } else setError('The call server did not move the call, so it stays with you.')
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : 'The call could not be moved to the queue.')
    } finally {
      setRequestingAction(false)
    }
  }
  function press(key: string) {
    play(tones[key]!, 140)
    if (phase === 'connected') setSent((value) => (value + key).slice(-24))
    else setNumber((value) => (value + key).slice(0, 24))
    setError('')
  }

  // The simulated network: progress, answer and time-outs.
  useEffect(() => {
    if (liveMode) {
      // A real call: give up if the call server never rings the browser phone.
      if (phase !== 'dialing') return
      const timer = window.setTimeout(() => {
        liveRef.current = false; setLiveMode(false); browser.hangup()
        setLiveNote('The call server did not ring the browser phone in time.')
        finish('cancelled')
      }, 40_000)
      return () => window.clearTimeout(timer)
    }
    if (phase === 'dialing') {
      const timer = window.setTimeout(() => setPhase('ringing'), 700)
      return () => window.clearTimeout(timer)
    }
    if (phase === 'ringing' || phase === 'incoming') {
      play([440, 480], 900)
      const ring = window.setInterval(() => play([440, 480], 900), 2500)
      const timer = window.setTimeout(
        () => (phase === 'incoming' ? finish('missed') : answer()),
        phase === 'incoming' ? 20000 : 2200,
      )
      return () => { window.clearInterval(ring); window.clearTimeout(timer) }
    }
  }, [phase, liveMode]) // eslint-disable-line react-hooks/exhaustive-deps
  function toggleNoise() {
    const next = !noise
    setNoise(next)
    try { localStorage.setItem('softphone.noise', next ? 'on' : 'off') } catch { /* the choice then lasts for this visit only */ }
    browser.applyNoiseReduction(next)
  }
  // Ringing tone made in this browser every 3 seconds for as long as the call is not connected: until the customer picks up.
  useEffect(() => {
    if (!liveMode || (phase !== 'ringing' && phase !== 'dialing' && phase !== 'incoming')) return
    play([440, 480], 1000)
    const ring = window.setInterval(() => play([440, 480], 1000), 3000)
    return () => window.clearInterval(ring)
  }, [liveMode, phase, sound]) // eslint-disable-line react-hooks/exhaustive-deps
  const answeredAt = call?.answeredAt
  useEffect(() => {
    if (phase !== 'connected' || !answeredAt) return
    const timer = window.setInterval(() => setSeconds(Math.round((Date.now() - answeredAt) / 1000)), 500)
    return () => window.clearInterval(timer)
  }, [phase, answeredAt])

  async function save() {
    if (!call?.outcome || saving) return
    setSaving(true); setError('')
    try {
      await apiRequest(base + '/calls', {
        method: 'POST',
        body: JSON.stringify({
          client_ref: call.ref, direction: call.direction, number: call.number, outcome: call.outcome,
          duration_seconds: call.duration, started_at: call.startedAt, disposition: null,
          ...(disposition ? { disposition_id: Number(disposition) } : {}),
          notes: notes.trim() || null, transferred_to: call.transferredTo,
        }),
      })
      reset(); setNumber(''); setLiveNote('')
      await cache.invalidateQueries({ queryKey: ['softphone-calls', org] })
      notify('Call saved')
    } catch (e) {
      if (e instanceof ApiError && e.fields.disposition_id) {
        setError(e.fields.disposition_id)
        setDisposition('')
        void wrapupChoices.refetch()
      } else setError(e instanceof Error ? e.message : 'Could not save this call.')
    } finally {
      setSaving(false)
    }
  }

  const live = phase === 'dialing' || phase === 'ringing' || phase === 'connected'
  const state = {
    idle: paused ? (agent ? 'Unavailable' : 'Paused') : !assignment.isSuccess ? 'Unavailable' : 'Ready', dialing: 'Dialing…', ringing: 'Ringing…', incoming: 'Incoming call',
    connected: held ? 'On hold' : 'Connected', wrapup: 'Wrap-up',
  }[phase]
  const rows = history.data ?? []
  const keypad = (
    <div className="phone-keys" role="group" aria-label="Dial pad">
      {keys.map(([key, letters]) => (
        <button type="button" key={key} aria-label={'Key ' + key} onClick={() => press(key)}>
          <b>{key}</b><small>{letters}</small>
        </button>
      ))}
    </div>
  )

  return (
    <div className="page-stack">
      <DirtyFormGuard dirty={phase !== 'idle'} />
      {!agent && <PageHeader title="Softphone" description={browser.state === 'off' || browser.state === 'failed'
        ? 'Practice the full call flow and keep a history. Calls are simulated unless live calling is switched on for your extension.'
        : 'Your browser is the phone. Calls to numbers on the lab list are real; any other number is a rehearsal.'}>
        <Button onClick={() => {
          void assignment.refetch()
          if (workspaceWide) void choices.refetch()
          else if (inventory.readable) inventory.retry()
          if (canReadHistory) void history.refetch()
        }} disabled={assignment.isFetching || history.isFetching || choices.isFetching}>
          <RefreshCw className={assignment.isFetching || history.isFetching ? 'refresh-spin' : ''}/>
          {assignment.isFetching || history.isFetching ? 'Refreshing…' : 'Refresh'}
        </Button>
      </PageHeader>}
      {assignment.isError && <ErrorState message={assignment.error.message} retry={() => void assignment.refetch()} />}
      <div className="phone-layout">
        <section className="panel phone" aria-label="Phone">
          <header>
            <div className="phone-line">
              <label htmlFor="softphone-extension">Extension</label>
              <select id="softphone-extension" aria-label="Softphone extension"
                value={selection?.extension_id ?? (lines.some(line => line.id === currentId) ? currentId : '') ?? ''}
                disabled={!!agent || !choicesReady || !assignment.isSuccess || phase !== 'idle' || controls.isPending}
                onChange={event => {
                  controls.reset()
                  const id = Number(event.target.value)
                  setSelection(id === currentId ? null : { extension_id: id, previous_id: currentId ?? null })
                }}>
                <option value="" disabled>{extension ? extension.name + ' · ' + extension.number : assignment.isPending ? 'Loading…' : workspaceWide && lines.length ? 'Select extension' : 'No extension linked'}</option>
                {lines.map(line => <option key={line.id} value={line.id} disabled={!!line.reason}>{line.name} · {line.number}{line.reason && ' — ' + line.reason}</option>)}
                {inventory.unconfigured.map(line => <option key={line.code} value={'asset-'+line.code} disabled>{line.name} · {line.code} — Unconfigured</option>)}
              </select>
              {!extension && !assignment.isPending && session?.permissions.includes('carriers.read') && <Link to="/admin/phones">Assign one in Extensions</Link>}
              {!extension && !assignment.isPending && agent && <small>Ask an administrator to assign your extension.</small>}
            </div>
            <span className="phone-availability">
              <Status tone={state === 'Ready' ? 'good' : 'warn'}>{state}</Status>
              {!agent && (assignment.data?.data.can_pause || paused) && <Button
                aria-label={paused ? 'Resume calls' : 'Pause calls'} disabled={phase !== 'idle' || controls.isPending || selection !== null}
                onClick={() => controls.mutate({ paused: !paused })}>{paused ? <Play /> : <Pause />}{paused ? 'Resume' : 'Pause'}</Button>}
            </span>
          </header>
          {assignment.isSuccess && extension && <div className="phone-did" aria-label="Phone numbers">
            <div className="phone-did-group" aria-label="Inbound numbers">
              <span className="phone-did-label">Inbound number{inboundNumbers.length === 1 ? '' : 's'} <small>(customers call these)</small></span>
              {inboundNumbers.length
                ? inboundNumbers.map(item => <div key={item.number} className="phone-did-row">
                  <strong>{item.display}</strong>
                  <small>{item.label && item.label + ' · '}rings {item.routes_to === 'Not assigned' ? 'nobody yet' : item.routes_to.toLowerCase()}</small>
                </div>)
                : <small>{workspaceWide ? 'No inbound numbers yet. Add one under Inbound → Numbers.' : 'No inbound number is assigned to your extension yet.'}</small>}
            </div>
            <div className="phone-did-group" aria-label="Outbound number">
              <label htmlFor="softphone-number" className="phone-did-label">Outbound number <small>(customers see this when you call)</small></label>
              {numbers.length > 1 && workspaceWide
                ? <select id="softphone-number" aria-label="Outbound number" value={outbound} disabled={phase !== 'idle' || pickNumber.isPending}
                  onChange={event => pickNumber.mutate(event.target.value)}>
                  {numbers.map(item => <option key={item.number} value={item.number}>{item.display} — {item.kind === 'inbound' ? 'inbound number' : 'extension caller ID'}</option>)}
                </select>
                : <div className="phone-did-row" id="softphone-number">
                  {outbound ? <strong>{numbers.find(item => item.number === outbound)?.display ?? outbound}</strong> : <small>No outbound number is set for this extension.</small>}
                </div>}
            </div>
            {pickNumber.isError && <ErrorState message={pickNumber.error.message}/>}
          </div>}
          {inventory.readable && inventory.failed && <ErrorState message="Could not load extension choices." retry={inventory.retry}/>}
          {workspaceWide && choices.isError && <ErrorState message="Could not load extension choices." retry={() => void choices.refetch()}/>}
          {selection !== null && <section className="phone-switch" aria-label="Confirm extension change">
            <p>Use {selected?.name ?? 'this extension'}{selected && ' · ' + selected.number} for your softphone?
              {!workspaceWide && selection.previous_id !== null && ' Your previous extension assignment will be released.'}</p>
            <div><Button variant="primary" disabled={!selected || !!selected.reason || controls.isPending}
              onClick={() => controls.mutate(selection)}>Use extension</Button>
              <Button disabled={controls.isPending} onClick={() => {setSelection(null); controls.reset()}}>Cancel</Button></div>
          </section>}
          {controls.isError && <ErrorState message={controls.error.message}/>}

          {browser.state !== 'off' && (
            <p role="status" className="phone-live">
              {browser.state === 'connecting' ? 'Browser phone: connecting…' : browser.state === 'failed' ? 'Browser phone: not connected. ' + browser.problem
                : 'Browser phone: connected' + (browser.problem ? '. ' + browser.problem : '')}
            </p>
          )}
          {liveNote && <p role="status" className="phone-live">{liveNote}</p>}
          {phase === 'idle' && (
            <form onSubmit={submit} className="phone-body">
              {canDial ? <>
                <div className="phone-display">
                  <input aria-label="Number to call" placeholder="Enter number" value={number} maxLength={36} autoComplete="off"
                    onChange={(e) => { setNumber(e.target.value.replace(/\s/g, '')); setError('') }} />
                  <button type="button" aria-label="Erase last digit" disabled={!number} onClick={() => setNumber(number.slice(0, -1))}><Delete size={18} /></button>
                </div>
                {keypad}
                <button type="submit" className="phone-call" disabled={!number || requestingAction || changingControls}><Phone size={18} />Call</button>
              </> : <p className="text-muted">{paused ? 'Resume availability to start new calls.' : !ready ? 'Waiting for softphone availability.' : 'Manual dial is disabled for your group.'}</p>}
              {error && <p role="alert">{error}</p>}
              <div className="phone-options">
                <Button aria-pressed={sound} onClick={() => setSound(!sound)}>{sound ? <Volume2 /> : <VolumeX />}Tones</Button>
                <Button aria-pressed={noise} onClick={toggleNoise}><AudioLines />Noise reduction: {noise ? 'on' : 'off'}</Button>
              </div>
              <MicrophoneCheck muted={false} />
            </form>
          )}

          {(live || phase === 'incoming') && call && (
            <div className="phone-body phone-active">
              <p className="phone-direction">{call.direction === 'inbound' ? 'Incoming' : 'Outgoing'}</p>
              <p className="phone-number">{call.number}</p>
              <p className="phone-timer" role="status">{phase === 'connected' ? state + ' · ' + clock(seconds) : state}</p>
              {phase === 'incoming' && (
                <div className="phone-pair">
                  <button type="button" className="phone-call" onClick={answer}><Phone size={18} />Answer</button>
                  {allows('hangup') && <button type="button" className="phone-hangup" disabled={requestingAction} onClick={() => void authorized('hangup', () => { if (liveRef.current) { liveRef.current = false; setLiveMode(false); browser.declineIncoming() } finish('declined') })}><PhoneOff size={18} />Decline</button>}
                </div>
              )}
              {phase === 'connected' && (
                <>
                  <div className="phone-controls">
                    <button type="button" aria-pressed={muted} onClick={() => { const next = !muted; setMuted(next); if (liveMode) browser.mute(next) }}>{muted ? <MicOff /> : <Mic />}{muted ? 'Unmute' : 'Mute'}</button>
                    {liveMode && <button type="button" aria-pressed={noise} onClick={toggleNoise}><AudioLines />Noise {noise ? 'on' : 'off'}</button>}
                    {warm === 'none' && <button type="button" aria-pressed={held} disabled={requestingAction} onClick={() => void toggleHold()}>{held ? <Play /> : <Pause />}{held ? 'Resume' : 'Hold'}</button>}
                    {liveMode && recordingOn && <button type="button" aria-pressed={recording === 'paused'} disabled={requestingAction} onClick={() => void toggleRecording()}><CircleDot />{recording === 'paused' ? 'Resume recording' : 'Pause recording'}</button>}
                    {!liveMode && <button type="button" aria-pressed={panel === 'keypad'} onClick={() => setPanel(panel === 'keypad' ? 'none' : 'keypad')}><Grid3x3 />Keypad</button>}
                    {allows('transfer') && warm === 'none' && <button type="button" aria-pressed={panel === 'transfer'} onClick={() => setPanel(panel === 'transfer' ? 'none' : 'transfer')}><PhoneForwarded />Transfer</button>}
                  </div>
                  {panel === 'keypad' && <><output aria-label="Digits sent">{sent || 'Press a key to send a tone'}</output>{keypad}</>}
                  {liveMode && recordingOn && <p role="status" className="phone-live"><CircleDot size={14} /> {recording === 'paused' ? 'Recording paused: nothing is being recorded.' : 'This call is being recorded.'}</p>}
                  {warm === 'consulting' && (
                    <div className="phone-transfer" role="group" aria-label="Warm transfer">
                      <p role="status">{consultJoined ? 'You are talking to ' + warmWith + '. The customer is on hold.' : 'Calling ' + warmWith + '… the customer is on hold.'}</p>
                      <div className="phone-pair">
                        <Button variant="primary" disabled={!consultJoined || requestingAction} onClick={() => void warmStep('merge')}><Users />3-way call</Button>
                        <Button disabled={requestingAction} onClick={() => void warmStep('cancel')}>Cancel consult</Button>
                      </div>
                    </div>
                  )}
                  {warm === 'conference' && <p role="status" className="phone-live"><Users size={14} /> Three-way call with {warmWith}. When you leave, they and the customer stay connected.</p>}
                  {panel === 'transfer' && allows('transfer') && warm === 'none' && (
                    <form className="phone-transfer" onSubmit={(e) => { e.preventDefault(); if (transferMode === 'queue') void submitQueue(); else void submitTransfer() }}>
                      {liveMode && (
                        <div className="phone-pair" role="group" aria-label="Transfer type">
                          <Button aria-pressed={transferMode === 'blind'} onClick={() => setTransferMode('blind')}>Transfer</Button>
                          <Button aria-pressed={transferMode === 'warm'} onClick={() => setTransferMode('warm')}>Warm transfer</Button>
                          <Button aria-pressed={transferMode === 'queue'} onClick={() => setTransferMode('queue')}>To queue</Button>
                        </div>
                      )}
                      {transferMode === 'queue' && liveMode
                        ? <p>{targets.data?.data.queues[0] ? 'The customer waits in the ' + targets.data.data.queues[0].name + ' with music until an agent who is not on another call is free.' : 'No queue is available.'}</p>
                        : targets.data?.data.extensions.length
                          ? <Field label="Transfer to"><ExtensionPicker options={targets.data.data.extensions} value={transfer} onChange={setTransfer} /></Field>
                          : <Field label="Transfer to"><input value={transfer} maxLength={36} onChange={(e) => setTransfer(e.target.value.trim())} placeholder={targets.isPending && targets.fetchStatus !== 'idle' ? 'Loading extensions…' : 'Extension or number'} /></Field>}
                      {transferMode === 'queue' && liveMode
                        ? <Button type="submit" variant="primary" disabled={!targets.data?.data.queues[0] || requestingAction}>Transfer to queue</Button>
                        : <Button type="submit" variant="primary" disabled={!NUMBER.test(transfer) || requestingAction}>{transferMode === 'warm' && liveMode ? 'Start consult' : 'Transfer call'}</Button>}
                    </form>
                  )}
                  <MicrophoneCheck muted={muted || held} live={liveMode} />
                </>
              )}
              {live && allows('hangup') && warm !== 'consulting' && (
                <button type="button" className="phone-hangup" disabled={requestingAction} onClick={() => void authorized('hangup', () => {
                  if (liveMode) { liveRef.current = false; setLiveMode(false); browser.hangup() }
                  finish(phase === 'connected' ? 'completed' : 'cancelled')
                })}>
                  <PhoneOff size={18} />{warm === 'conference' ? 'Leave call' : phase === 'connected' ? 'Hang up' : 'Cancel call'}
                </button>
              )}
              {error && <p role="alert">{error}</p>}
            </div>
          )}

          {phase === 'wrapup' && call?.outcome && (
            <form className="phone-body" onSubmit={(e) => { e.preventDefault(); void save() }}>
              <p className="phone-number">{call.number}</p>
              <p className="phone-timer" role="status">
                {outcomes[call.outcome]} · {clock(call.duration)}{call.transferredTo ? ' · Transferred to ' + call.transferredTo : ''}
              </p>
              <Field label="Disposition">
                <select aria-label="Disposition" value={disposition} disabled={saving || !wrapupChoices.isSuccess || !wrapupChoices.data.length}
                  onChange={(e) => { setDisposition(e.target.value); setError('') }}>
                  <option value="" hidden>{wrapupChoices.isPending ? 'Loading dispositions…'
                    : wrapupChoices.isError ? 'Dispositions unavailable' : wrapupChoices.data.length
                      ? 'Select disposition (optional)' : 'No dispositions available'}</option>
                  {wrapupChoices.data?.map(choice => <option key={choice.id} value={choice.id}>
                    {session?.role === 'super_admin' ? choice.label + ' · ' + (choice.campaign_name ?? 'All campaigns') : choice.label}
                  </option>)}
                </select>
              </Field>
              {disposition && <Button type="button" variant="quiet" disabled={saving} onClick={() => setDisposition('')}>Clear disposition</Button>}
              {wrapupChoices.isError && <ErrorState message="Could not load dispositions." retry={() => void wrapupChoices.refetch()}/>}
              <Field label="Notes"><textarea rows={3} maxLength={500} value={notes} onChange={(e) => setNotes(e.target.value)} placeholder="Do not enter real personal data" /></Field>
              {error && <p role="alert">{error}</p>}
              <div className="phone-pair">
                <Button type="submit" variant="primary" disabled={saving}>{saving ? 'Saving…' : 'Save call'}</Button>
                <Button disabled={saving} onClick={reset}>Discard</Button>
              </div>
            </form>
          )}
        </section>

        <section className="phone-history">
          {!canReadHistory ? <div className="panel p-4"><h2>My recent calls</h2><p className="text-muted">Call history is disabled for your group.</p></div> :
            history.isPending ? <Skeleton /> : history.isError ? <ErrorState message={history.error.message} retry={() => void history.refetch()} /> : (
            <DataTable
              title="My recent calls" serverDate={{value: historyDate, change: setHistoryDate}}
              register={agent ? { recordName: 'call', selectRows: false, emptyDescription: 'Saved rehearsal calls will appear here.' } : undefined}
              rows={rows}
              rowId={(r) => r.id}
              empty="No saved calls yet"
              searchPlaceholder="Search number or notes"
              searchValue={(r) => [r.number, r.notes, outcomes[r.outcome]].join(' ')}
              actionLabel={(r) => r.number}
              columns={[
                { id: 'number', label: 'Number', value: (r) => r.number, render: (r) => <span className="phone-row">{r.direction === 'inbound' ? <PhoneIncoming /> : <PhoneOutgoing />}{r.number}</span> },
                { id: 'outcome', label: 'Outcome', value: (r) => outcomes[r.outcome] },
                { id: 'duration', label: 'Duration', value: (r) => r.duration_seconds, render: (r) => clock(r.duration_seconds) },
                { id: 'disposition', label: 'Disposition', value: (r) => r.disposition_label ?? '—' },
                { id: 'started', label: 'When', value: (r) => r.started_at, render: (r) => new Date(r.started_at).toLocaleString() },
              ]}
              actions={canDial ? (r) => <Button disabled={phase !== 'idle'} onClick={() => { setNumber(r.number); window.scrollTo({ top: 0 }) }}>Redial</Button> : undefined}
            />
          )}
        </section>
      </div>
    </div>
  )
}
