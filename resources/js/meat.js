export const levels = {
  steak: { icon: '🥩', name: 'Стейк', about: 'без мяса никуда' },
  sausage: { icon: '🌭', name: 'Сосиска', about: 'мясо есть, но сомнительное' },
  salad: { icon: '🥗', name: 'Салат', about: 'Клоды почти справляются сами' },
  broccoli: { icon: '🥦', name: 'Брокколи', about: 'мясо не потревожено' },
}

const rules = new Intl.PluralRules('ru')

/** plural(2, ['раз', 'раза', 'раз']) → "2 раза" */
export function plural(n, [one, few, many]) {
  const form = rules.select(n)
  return `${n} ${form === 'one' ? one : form === 'few' ? few : many}`
}
