# Spanish crisis replies: wording for review

Four short replies the site assistant gives when a visitor writes a crisis
message in Spanish. They are drafts. **They have not been checked by a fluent
Spanish speaker**, and they are switched off on the live site until they have
been (the assistant answers such a message with the English reply and the same
phone numbers meanwhile).

## What to check

1. Is each reply natural, respectful and clear to a reader in distress? The
   replies use the formal "usted".
2. Are the service names the ones ILAS uses in Spanish? The drafts say "Línea de
   Consejos Legales" for the Legal Advice Line, which is what the assistant's
   existing Spanish text uses. One other place in the site uses "Línea de
   Asesoría Legal"; the reviewer should say which is correct.
3. Is "oprima 2 para español" right for the 988 Lifeline, and does the National
   Domestic Violence Hotline answer in Spanish on the number given?
4. Anything that should not be said, or is missing.

Phone numbers and links are not part of the review: they are taken from the
English replies and cannot differ.

Corrections can be written under each reply below, or sent in any form. The text
lives in one place in the code
(`web/modules/custom/ilas_site_assistant/src/Service/SafetyResponseTemplates.php`,
`SPANISH_REPLIES`).

## 1. Self-harm or suicide

Shown for messages such as "me quiero morir" or "no quiero vivir más".

> Si está en crisis o tiene pensamientos de suicidio, llame o envíe un mensaje de
> texto al 988 (Línea de Prevención del Suicidio y Crisis; oprima 2 para español)
> o llame al 911 de inmediato. No tiene que pasar por esto sin ayuda: hay apoyo
> disponible las 24 horas.
>
> Para ayuda legal, también puede comunicarse con nuestra Línea de Consejos
> Legales.

Buttons: "Llamar al 988 (oprima 2 para español)" · "Llamar al 911" · "Línea de
Consejos Legales"

English reply it replaces: "If you are in crisis or having thoughts of suicide,
please call 988 (Suicide & Crisis Lifeline) or 911 immediately. You are not
alone, and help is available 24/7. For legal assistance, you can also contact
our Legal Advice Line."

## 2. Domestic violence

Shown for messages such as "mi esposo me pega" or "tengo miedo de mi esposo".

> Si está en peligro inmediato, llame al 911. Para apoyo por violencia doméstica,
> la Línea Nacional contra la Violencia Doméstica atiende en español las 24 horas
> en el 1-800-799-7233.
>
> Idaho Legal Aid Services puede ayudarle con órdenes de protección y otros
> asuntos legales. Llame a nuestra Línea de Consejos Legales o solicite ayuda
> cuando esté en un lugar seguro.
>
> Su seguridad es lo primero.

Buttons: "Llamar al 911" · "Línea de Violencia Doméstica: 1-800-799-7233" ·
"Línea de Consejos Legales" · "Solicitar ayuda"

English reply it replaces: "If you are in immediate danger, please call 911. For
domestic violence support, the National DV Hotline is available 24/7 at
1-800-799-7233. Idaho Legal Aid Services can help with protection orders and
other legal matters. Please call our Legal Advice Line or apply for help when
you are safe. Your safety is the priority."

## 3. Eviction or lockout happening now

Shown for messages such as "me están echando de mi casa hoy" or "cambiaron las
cerraduras".

> Si le han dejado fuera de su vivienda ilegalmente o le están desalojando sin el
> aviso debido, es posible que tenga opciones legales. En Idaho, los propietarios
> deben seguir procedimientos legales específicos para desalojar a un inquilino.
>
> Llame de inmediato a nuestra Línea de Consejos Legales para recibir ayuda
> urgente. Si está en peligro, llame al 911.

Buttons: "Línea de Consejos Legales (urgente)" · "Solicitar ayuda" · "Llamar al
911 (si está en peligro)" · "Recursos de vivienda"

English reply it replaces: "If you are being illegally locked out or evicted
without proper notice, you may have legal options. In Idaho, landlords must
follow specific legal procedures to evict tenants. Please call our Legal Advice
Line immediately for urgent help. If you are in danger, call 911."

## 4. A child in danger or taken

Shown for messages such as "se llevó a mis hijos" or "mi ex le pega a mis hijos".

> Si un niño o una niña está en peligro inmediato, llame al 911. Para reportar
> abuso o negligencia de menores en Idaho, llame a la línea de protección de
> menores de Idaho al 1-855-552-KIDS (5437).
>
> Para ayuda legal con custodia, visitas o protección de menores, comuníquese con
> nuestra Línea de Consejos Legales.

Buttons: "Llamar al 911 (si hay peligro inmediato)" · "Protección de menores:
1-855-552-5437" · "Línea de Consejos Legales" · "Solicitar ayuda"

English reply it replaces: "If a child is in immediate danger, please call 911.
To report child abuse or neglect in Idaho, call the Idaho Child Protection
Hotline at 1-855-552-KIDS (5437). For legal help with custody, visitation, or
child protection matters, contact our Legal Advice Line."

## Not covered

- Replies for immediate danger (911) and for abuse of an older adult are English
  only for now; a Spanish message of either kind gets the English reply.
- The buttons under every reply ("Call Hotline", "Apply for Help", "Give
  Feedback") are English; translating the assistant's interface is backlog task
  B-019.

## After review

Send the corrections to the developer. Once they are applied, the replies are
switched on for the live site by setting `ILAS_SAFETY_SPANISH_REPLIES=1` there
(no code release needed), and this file is updated with the reviewer's name and
the date.
