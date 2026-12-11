type Attributes = Record<string, string | number>
type Choice = [label: string, field: string, value: string]
type View = { search: string; choices?: Choice[]; defaults?: Attributes }
const choices = (field: string, values: string[]): Choice[] => values.map(v=>[v,field,v])

export const registerViews: Record<string, View> = {
  'caller-id-sources': {search:'Search name or purpose', choices:choices('strategy',['Random','By state','By area code','CID API']),defaults:{strategy:'Random'}},
  'transfer-destinations': {search:'Search name or destination',choices:[['Live','active','Yes'],['Off','active','No']],defaults:{active:'Yes'}},
  'remote-agents': {search:'Search by name',choices:[['Taking calls','active','Yes'],['Off','active','No']],defaults:{active:'Yes'}},
  conferences: {search:'Search rooms by name or extension',choices:[['Open','open','Yes'],['Closed','open','No']],defaults:{open:'Yes'}},
  'dial-patterns': {search:'Search name or pattern',choices:choices('context',['Outbound','Internal','Feature'])},
  'lead-vendors': {search:'Search vendor, contact or email',choices:[['Active','status','active'],['Inactive','status','inactive']],defaults:{status:'active'}},
  'audio-library': {search:'Search by name or notes',choices:[['Active','status','Active'],['Inactive','status','Inactive'],['Default voice','default_voice','Yes']],defaults:{status:'Active'}},
  soundboards: {search:'Search soundboards'},
  'time-conditions': {search:'Search time conditions'},
  'agent-scripts': {search:'Search script name',choices:[['Active','status','Active'],['Inactive','status','Inactive'],['Default','default_script','Yes']],defaults:{status:'Active'}},
  'disposition-codes': {search:'Search code or label',choices:choices('category',['Contact','No contact','Sale','Do not call','Callback','System','Blacklist','Other'])},
  'pause-codes': {search:'Search code or label',choices:[['Billable','billable','Yes'],['Not billable','billable','No']],defaults:{billable:'No'}},
  'custom-fields': {search:'Search name or label',choices:[['Required','required','Yes'],['Optional','required','No'],['Read-only','read_only','Yes']],defaults:{required:'No',read_only:'No'}},
  'lead-filters': {search:'Search name or description',choices:[['Active','active','Yes'],['Inactive','active','No']],defaults:{active:'Yes'}},
}

export function registerFilter(kind:string) {
  const view=registerViews[kind]
  if(!view?.choices)return undefined
  const options=view.choices
  return {label:'Filter '+kind.replaceAll('-',' '),segmented:true,options:options.map(([label])=>({value:label,label})),
    match:(row:{fields:Record<string, unknown>},selected:string)=>options.some(([label,key,value])=>
      selected===label && (row.fields[key] ?? view.defaults?.[key])===value)}
}
