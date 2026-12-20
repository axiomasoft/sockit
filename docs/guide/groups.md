# Groups: установка и использование

`sockit.groups` — необязательный модуль; SocKit владеет только группой и её участниками. Хост владеет identity, installation, доступом и решением о согласии. Институциональные роли и контуры не становятся членством автоматически. Создатель группы также не становится участником.

## Установка панели

Предложите модуль через `SocKit\Groups\GroupsServiceProvider` в service provider приложения, включите `sockit.groups` в `modules.enabled` и выберите его в определении конкретной панели. Offering, enabling и selection — разные шаги. Настройте owner connection, host target и surface policies, `ActionAuthorizer`, `MembershipConsent` и локальный `MutationAuthorityFence`. Для group audience явно подключите `SocKit\Groups\GroupAudienceResolver` как `AudienceResolver`; если хост имеет другой namespace групп, он должен сам маршрутизировать resolver. Все обращения к аудитории проходят через `AudienceGate`.

В отдельном Laravel consumer с настроенными descriptors и PSR-4 mapping проверенный генератор можно вызвать так:

```sh
php artisan sockit:make-panel Clubs --id=acme.clubs --host=club --modules=sockit.groups --prefix=clubs_ --connection=owner_a --dry-run
php artisan sockit:make-panel Clubs --id=acme.clubs --host=club --modules=sockit.groups --prefix=clubs_ --connection=owner_a
php artisan sockit:panel:migrations acme.clubs
```

Зарегистрируйте выданный panel provider в конфигурации SocKit и примените конкретный migration path из manifest на проверенном owner connection. Generated `groups` и `group_members` models принадлежат приложению. Для существующей панели добавьте модуль в enabled и panel selection, затем `php artisan sockit:panel:migrations acme.clubs --upgrade`; проверьте manifest и примените выданный additive path. Старые snapshots и custom provider/model files не перезаписываются; `manual_changes_required` требует ручной сверки bindings. Подробнее о preflight, rollback и disable: [runbook](../guides/panel-install-upgrade.md). P5.6 проверил установленный consumer и upgrade, включая custom files; это не проверка конкретного production deployment.

## API и переходы

Получите `SocKit\Groups\Groups` из контейнера и доверенный `OperationHandle` для management surface. `create($handle, new GroupCommand(JoinPolicy::Auto, 'Chess'), $envelope)` создаёт группу; `read($handle, $resource)` возвращает `GroupView`; `setJoinPolicy` принимает `GroupCommand($policy, resource: $resource)` и expected revision. Методы `join`, `leave`, `approve`, `invite` принимают `MembershipCommand` и `CommandEnvelope`; `digest($handle, $input, $expectedRevision)` вычисляет digest для конверта. Для self join/leave subject берётся из handle; approve/invite принимают целевого `ActorRef` как `subject`, а не как исполнителя. `lookup($handle, $namespace, $key)` проверяет текущий доступ перед выдачей receipt. Команды membership требуют expected revision группы.

| Policy | Начальное состояние и действие | Результат |
|---|---|---|
| Auto | отсутствует/left + join | active |
| Approval | отсутствует/left + join; pending + approve | pending; active соответственно |
| Invite | отсутствует/left + invite; invited + self join | invited; active соответственно |
| Closed | join/invite/approve | отклонено |
| Любая | active/pending/invited + self leave | left |

Остальные комбинации отклоняются с revision conflict, в том числе устаревшие pending/invited при смене policy; сначала отмените их через self leave. Pending и invited — сохранённые состояния, операция возвращает Confirmed, но они не дают membership. Повтор с исходными key/digest проходит текущие guards; иной digest конфликтует. Новый key для уже достигнутого состояния отклоняется без новой revision или события; после CAS conflict вызывающий сам перечитывает состояние и решает дальнейшее действие, не выполняя автоматический retry с новым key.

## Consent и content surface

Хост обязан связать `MembershipConsent`: `assess(OperationHandle, MembershipActivation)` проверяет именно subject и возвращает `ConsentDecision` с generation вне транзакции; `recheck(handle, activation, captured)` локально доказывает актуальность после ожидания locks на том же owner connection и удерживает fence до commit. Даже если согласие не требуется, хост явно возвращает allow. Unknown, ошибка или устаревший факт запрещают активацию; leave не требует consent. Хост хранит и отзывает собственное решение и обеспечивает текущий admission при чтении.

Management surface привязана к host entity, на ней создают группу и управляют membership. Для контента объявите отдельный surface kind с host type `sockit.group`, создайте `SurfaceRef` той же панели с host value равным ID группы и incarnation 1; подключите нужные `posts`/`reactions`. Для `AudienceSpec::group(new GroupRef($resource->id))` wire `GroupRef` остаётся неизменным, поиск ограничен panel и installation текущей surface. Запись group audience поддерживается только на surface именно этой группы; host containment и admission обязательны. Active membership нужна наряду с ними, авторство не обходит revoke; read-only и archive не дают запись.

Поддержанный fence profile использует PostgreSQL и один owner connection: после receipt и surface locks проверяются management surface и group до post/reaction; локальные host/consent fences должны участвовать в том же порядке и быть доказуемыми после ожидания. Сетевые решения получают вне транзакции. Недоказуемая или удалённая authority отклоняется; межбазовая атомарность и мгновенный remote revoke не обещаны. Исторический receipt сам по себе не даёт текущий доступ к группе или контенту.
