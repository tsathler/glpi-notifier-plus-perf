# Changelog

All notable changes to this project are documented in this file.
The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.5.0] - 2026-12-30

### Added
- Three layouts for the bell panel, chosen in the preferences: corner card
  (default), side drawer and compact list.
- Theme preference: same as GLPI (default), light or dark. It applies to the
  panel, the preferences and the notifications page.
- The panel shows a loading message, and an error with "Try again" when the
  list cannot be loaded. Before, it stayed blank.

### Changed
- New look for the bell, the preferences and the notifications page, readable
  on every GLPI palette, on phones and with the keyboard (Escape closes the
  panel).
- The notifications page shows one row per item instead of a 12-column table
  that did not fit the screen. The requester and the text excerpt were removed;
  the priority only shows from "High" up.
- The notifications page follows the "ended tickets display" preference.
- Titles no longer start with "[Ticket #1]": the number has its own place.
- Per-type, sound per queue and less used preferences are collapsed.

### Removed
- GLPI 10 support: the minimum version is 11.0.0, as the README already said.
- `js/` and `css/`, exact copies of the files in `public/`.
- Unused methods, and the unused `unread` count in the `mark*.php` responses.

### Fixed
- The "notify others" recipients and the "Others" tab used the STEAL right bit
  (16384) instead of READALL (1024): users who can see all tickets got no
  notifications, while users with only STEAL got titles from the whole entity.
- Approvals: the validator (user or group) is notified on GLPI 11, accepted
  approvals notify the actors, and editing a pending request no longer says
  "accepted". The notifications page tells accepted from refused.
- Notifications page: "mark as read" acted on the ticket with the same number
  when used on a change, problem or project task, and did nothing on
  unassigned tickets.
- Notifications page: priority labels were inverted.
- Opening an assigned ticket no longer stores a false "New unassigned ticket".
- Refusing a solution notifies again: GLPI does not fire a solution hook for it,
  so nobody was told.
- Groups: members of a parent group with recursive membership are notified for
  its child groups, as in GLPI. Before, it was the other way round.
- Private tasks and followups no longer notify requesters or requester groups.
- "Mark all as read" in the bell works on the "Ended" tab and sends one request.
- Notifications page: page count with the "multiple" message style.
- Solved tickets without assignee no longer appear in the "New" tab.
- "Item updated" no longer depends on who edited the item before.
- Upgrading from the original plugin failed when `update_message_style` was missing.
- Editing or completing a task, or editing a followup, is no longer announced as
  a new one. On a task edit only a newly named technician or group is notified.
- The group in charge of a task is notified.
- "Mark all as read" no longer touches notifications of entities not on screen.
- Removing a person or a group from an item keeps the notifications of whoever
  is still an actor by another path.
- Changing the e-mail options of an assignee is no longer a new assignment.
- Deleting an approval request removes its "Validation requested" notification.
- Actions by e-mail or automatic actions: authors no longer get their own
  message, and the last editor is no longer skipped by mistake.
- Two different messages about the same item within 60 seconds are both kept.
- "Notify others" also works when the author is the only actor of the item.
- Changes, problems and project tasks in the trash leave the bell.
- The cleanup of old notifications runs regularly, and counts the days since the
  ticket was closed or solved, not since the notification was created.
- Turning on "show resolved/closed" no longer marks changes, problems or project
  tasks with the same number as read.
- Bell counters: they match the notifications page, include items of users who
  cannot see all tickets, and a hidden tab is no longer kept selected. The last
  tab used is remembered (it never was).
- Sound: rings for notifications that arrive between two pages, once across
  browser tabs, and turning it off takes effect without a reload.
- Preferences: saving is blocked until they load, errors are shown, and options
  hidden from the user keep their value.
- Expired sessions and failed requests show a message on the notifications page,
  and the bell resumes when the user comes back to the tab.
- Late answers no longer replace the current list.
- Notifications page: the "Event" column shows what happened, "Expand" appears
  only when there is something to expand, and hidden resolved/closed items are
  not listed or counted.
- English, French, Spanish and Dutch users no longer see Portuguese texts.
  Status and priority names come from GLPI.
- The bell can be used with the keyboard, and items can be opened in a new tab.
- The "nothing here" message was cut off behind the panel footer.
- Each event has its own icon and colour, and tickets waiting for approval show
  their status.
- The limit of 200 recipients also covers unassigned tickets, transfers and
  "notify others". Actors come first; the other technicians still see a new
  unassigned ticket in the bell.
- Fewer queries when the bell opens: read access is checked in one query per
  item type instead of several per item.

### Security
- "Assign to me" (`ajax/assignme.php`) now checks that the user can read the
  ticket and may assign it to themselves. Before, any central user could become
  the assigned technician of any ticket, including closed ones or tickets in
  other entities.
- The notifications page no longer shows the text of private tasks.
- `ajax/markreadreactive.php` checks that the user can read the ticket. Before,
  any logged-in user could store a notification for any ticket and then read its
  title, description and requester on the notifications page. The page also
  checks the read right before showing item details.
- Unassigned items are only announced to, and listed for, technicians whose
  profile can see them ("view all", or "view new tickets" for new tickets).
- The bell and the page hide items sent because of a profile right that the
  current profile no longer has.
- The `ajax/mark*.php` endpoints refuse a plain GET: an image in a ticket could
  mark the notifications of whoever opened it as read.
- The bell and the page only show items the user can still read in GLPI. Before,
  whoever left a group, or was replaced on a task, kept seeing the title and the
  current status. A technician with a task on a ticket that GLPI does not let
  them open no longer sees that notification either.
- Leaving the team of a project task removes its notifications.
- Users of the self-service interface no longer get the names of technicians
  from the plugin endpoints: their entity may hide them.
- Private followups and tasks only notify assignees whose profile can see
  private ones.
- "Assign to me": two people taking the same ticket at once no longer both
  become assignees.

## [1.4.1] - 2026-11-18

### Changed
- The bell lists notifications for the entities active in the GLPI session
  (entity selector) instead of every entity of the user's central profiles.
- Poll interval raised from 30 s to 60 s; polling pauses while the tab is
  hidden and stops after a 401/403 response (expired session).

### Fixed
- Unread notifications were never purged: unread rows for tickets closed more
  than 7 days ago or solved more than 30 days ago are now removed by the
  periodic cleanup.

### Performance
- `ajax/list.php` no longer loads the user's whole unread backlog: the query is
  bounded to the newest rows and actor, status and category lookups are
  batched instead of running several queries per notification.

## [1.4.0] - 2026-05-18

### Adicionado
- **Página completa de notificações** acessível pelo botão "Ver todas" no sino — lista paginada com 12 colunas: Chamado, Nº, Data/Hora, Status, Prioridade, Entidade, Requerente, Tipo, Usuário, Evento, Detalhe, Ações
- Filtro por **status atual** do chamado (Novo, Em andamento, Pendente, Resolvido, Fechado)
- Filtro por **período** (Hoje, Últimos 7 dias, Últimos 30 dias)
- **7 abas** na página completa espelhando o sino (Todos, Novos, Meus, Equipe, Demais, Resolvidos, Fechados)
- Toggle "Mostrar lidas" para consultar histórico completo
- **Agrupamento por ticket** na página completa respeitando o `update_message_style` do usuário (Prioritária / Combinadas / Múltiplas)
- Modo **Combinadas** com botão de expansão para ver todos os eventos do ticket
- **Botão Assumir** na aba Novos — técnico assume o chamado sem abrir o ticket, status muda para Em atendimento automaticamente
- **Refresh automático** da página completa a cada 30 segundos (igual ao sino)
- "Marcar tudo como lido" na página completa respeita a aba ativa
- Sino minimiza automaticamente ao entrar na página completa e reabre ao sair
- **Notificação de solução recusada** — técnico é notificado quando o solicitante recusa a solução proposta (EVENT_SOLUTION_REFUSED)
- **ITILValidation** — notifica aprovador quando validação é solicitada e atores quando aprovada/recusada
- **Notificação ao transferir chamado** entre entidades — técnicos da entidade destino são notificados
- Ator removido do ticket para de receber notificações daquele chamado (Ticket_User/Change_User/Problem_User PURGE)
- Grupo removido do ticket: membros param de receber notificações, exceto se ainda forem atores por outro caminho
- Botão "Ver todas" no rodapé do sino

### Corrigido
- **Followup privado** agora notifica apenas técnicos assignees (type=2), nunca o solicitante
- Notificação dupla ao recusar solução — EVENT_STATUS_CHANGED suprimido quando causado por recusa de solução
- CSS do sino isolado do CSS da página completa — estilos do Bootstrap não vazam para dentro do painel
- Paginação da página completa opera sobre **grupos de tickets**, não eventos individuais — badges e contagens corretas
- Badges da página completa contam tickets únicos por aba (igual ao sino)
- `update_message_style` respeitado corretamente na página completa
- URLs do AJAX da página completa usam `CFG_GLPI.root_doc` (igual ao sino) em vez de `Plugin::getWebDir()`
- Filtro de status filtra pelo **status atual** do chamado, não pelo tipo do evento da notificação
- `array_filter` com `match()` dentro de closure substituído por variável `$cutoff` pré-calculada (compatibilidade PHP)

## [1.3.1] - 2026-05-16

### Corrigido
- Filtro de entidade não aplicado em `countUnread()` e `countUnreadGroups()` — badge do sino exibia contagem de notificações de todas as entidades, ignorando o acesso do usuário
- `handleItilGroupLink()` notificava usuários inativos/deletados ao atribuir um grupo a um ticket
- `handleProjectTaskTeamLink()` notificava usuários inativos/deletados em tarefas de projeto
- `cleanNotificationsForEntityTransfer()` não considerava entidades ancestrais ao verificar acesso após transferência de chamado
- Ticket mergeado permanecia no sino — notificações de tickets deletados/mergeados são filtradas e limpas automaticamente no próximo poll
- Queries redundantes em `handleFollowup`, `handleItilTask` e `handleSolution` (objeto parent carregado duas vezes)

## [1.3.0] - 2026-05-15

### Adicionado
- Filtro por entidade em chamados sem atribuição — técnicos só veem chamados das entidades que têm acesso
- Filtro por entidade no notify_others — supervisores só recebem notificações de chamados das entidades que têm acesso
- Suporte a subgrupos aninhados — grupos com recursive_membership=1 notificam membros de subgrupos automaticamente
- Suporte a perfis recursivos — perfis com is_recursive=1 cobrem entidades filhas automaticamente
- Limpeza automática ao transferir chamado entre entidades — remove notificações de usuários sem acesso à nova entidade
- Status de Change e Problem exibido nas notificações (além de Ticket)
- Limpeza automática de notificações lidas há mais de 30 dias
- Limpeza automática de notificações de usuários deletados/inativos
- Limite de tickets reativos (aba Novos) aumentado de 25 para 100
- Proteção de performance: máximo de 200 destinatários por notificação

### Corrigido
- Tickets mesclados/deletados via merge do GLPI agora são limpos automaticamente do sino
- Erro SELECT DISTINCT no DBmysqlIterator ao buscar entidades do usuário
- Tickets na entidade raiz (id=0) não apareciam na aba Novos
- Técnico com perfil Self-Service em uma entidade não recebe notificações de chamados dessa entidade

## [1.2.0] - 2026-05-14

### Adicionado
- Aba **Demais** visível apenas para usuários com direito STEAL em tickets (bit 16384 = Admin, Super-Admin, Supervisor, Beholder)
- Toggle "Notificar movimentações em chamados que tenho acesso" restrito aos mesmos perfis com permissão
- Toggle para mostrar/ocultar chamados resolvidos e fechados individualmente
- Opção de exibir resolvidos e fechados em abas separadas ou unificados como "Encerrados"
- Ao ativar as abas de encerrados, notificações antigas são automaticamente marcadas como lidas
- Configuração de som por fila (Novos, Meus, Equipe, Demais, Encerrados)
- Sub-toggles de som ficam ocultos quando som principal está desligado
- Som de Encerrados desligado por padrão

### Corrigido
- Notificações de followup, tarefa e solução agora também notificam usuários com notify_others
- Notificações de tickets deletados/mesclados são limpas automaticamente
- Preferência update_message_style e resolved_closed_style carregando corretamente como string
- Contador do sino consistente com badges das abas
- Filtro de itens visíveis respeita configuração individual de resolvidos/fechados

## [1.1.0] - 2026-05-11

### Adicionado
- Notificações para chamados sem atribuição chegados por **e-mail** (coletor)
- 5 abas de categorização: Todos, Novos, Meus, Equipe, Demais
- Badges individuais por aba com contagem de tickets únicos
- Abas Resolvidos e Fechados (7 abas no total)
- Som de notificação com toggle por usuário
- Status do chamado exibido em cada notificação com cor correspondente
- Marcar como lido automaticamente ao abrir o chamado pelo GLPI
- Marcar tudo como lido por aba ativa
- Estilo de mensagem de atualização configurável
- Mensagens específicas por tipo de alteração (categoria, prioridade, atores, descrição)
- "Novo acompanhamento" em vez de "Novo comentário"
- Tradução completa para Português do Brasil, English, Français, Español, Nederlands

## [1.0.2] - 2026-05-06

### Alterado
- Aba não lida como padrão ao abrir o painel
- Tratamento visual mais forte para notificações não lidas
- Notificações agrupadas por item de origem com contador de atualizações
- Badge do sino conta itens únicos, não eventos individuais

### Corrigido
- Drift de arquivos entre js/ e public/ no GLPI 11

## [1.0.1] - 2026-04-29

### Corrigido
- Compatibilidade com GLPI 11: endpoints ajax protegidos contra redefinição de GLPI_ROOT

## [1.0.0] - 2026-04-14

Versão inicial.

[Unreleased]: https://github.com/tsathler/glpi-notifier-plus-perf/compare/v1.5.0...HEAD
[1.5.0]: https://github.com/tsathler/glpi-notifier-plus-perf/compare/v1.4.1...v1.5.0
[1.4.1]: https://github.com/tsathler/glpi-notifier-plus-perf/compare/v1.4.0...v1.4.1
[1.4.0]: https://github.com/RicardoBarboza/glpi-plugin-notifier-plus/releases/tag/v1.4.0
