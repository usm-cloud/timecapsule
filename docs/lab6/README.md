# Лабораторная работа №6. Масштабирование и балансировка нагрузки. Elastic Load Balancing, Amazon EC2 Auto Scaling

- **Студент:** Semion Dubrovschii
- **Группа:** I2402
- **Специальность:** Informatică
- **Уровень:** продвинутый
- **Репозиторий:** https://github.com/usm-cloud/timecapsule
- **Регион:** `eu-central-1` (Frankfurt), VPC `timecapsule-dev-vpc` (`10.7.0.0/16`)

Отчёты прошлых работ: ЛР2 в [README.md](../../README.md), ЛР3 в [docs/lab3/README.md](../lab3/README.md), ЛР4
в [docs/lab4/README.md](../lab4/README.md), ЛР5 в [docs/lab5/README.md](../lab5/README.md).

## 1. Базовый уровень

Ресурсы Части 1 названы с префиксом `lab6-` и помечены тегом `Lab=lab6`.

### Задание 1. Балансировщик

![lab6-alb-sg](screenshots/01a-lab6-sgs.png)
![lab6-web-sg](screenshots/01b-lab6-sgs.png)
Серверы `lab6-web-sg` принимают HTTP только от балансировщика (`lab6-alb-sg`).

![target group](screenshots/02-lab6-tg.png)
![alb](screenshots/03-lab6-alb.png)
![503](screenshots/04-lab6-503.png)

### Задание 2. Группа Auto Scaling

![launch template](screenshots/05a-lab6-lt.png)
![launch template network](screenshots/05b-lab6-lt.png)
В шаблоне нет подсети, публичный адрес включён (в подсетях он не выдаётся сам). User data ставит nginx.

![asg](screenshots/06-lab6-asg.png)
![policy](screenshots/07-lab6-policy.png)
![healthy](screenshots/08-lab6-healthy.png)
![server 1](screenshots/09a-lab6-server-1.png)
![server 2](screenshots/09b-lab6-server-1.png)
При обновлении страницы отвечают по очереди два сервера, по одному в каждой зоне.

### Задание 3. Нагрузка

Нагрузка шла 10 минут, с 14:34 до 14:44 (время по Кишинёву, на скринах UTC).

![alarm graph](screenshots/10-lab6-alarm-graph.png)
![alarm history high](screenshots/11a-lab6-alarm-history.png)
![alarm history low](screenshots/11b-lab6-alarm-history.png)
![targets 4](screenshots/12-lab6-targets-4.png)
![activity](screenshots/13-lab6-activity.png)

| Время | Что произошло |
|---|---|
| 14:39 | метрика 225 при цели 50, `AlarmHigh` в `ALARM` |
| 14:40 | группа запустила два сервера, 2 → 4 |
| 14:41 | на четырёх серверах метрика упала до 116–127 |
| 15:02 | `AlarmLow` в `ALARM`, через 18 минут после конца нагрузки |
| 15:02, 15:04 | группа удаляла по одному серверу: 4 → 3 → 2 |
| 15:10 | последний лишний сервер удалён, через 26 минут после конца нагрузки |

### Завершение Части 1

![cleanup](screenshots/14-lab6-cleanup.png)

## 2. Продвинутый уровень

| Ресурс              | Имя                            |
|---------------------|--------------------------------|
| Таблица DynamoDB    | `timecapsule-dev-sessions`     |
| Политика IAM        | `timecapsule-dev-app-sessions` |
| Образ (AMI)         | `timecapsule-dev-app-lab6`     |
| Шаблон запуска      | `timecapsule-dev-app-lt`       |
| Целевая группа      | `timecapsule-dev-tg`           |
| Балансировщик       | `timecapsule-dev-alb`          |
| Группа Auto Scaling | `timecapsule-dev-asg`          |
| SG балансировщика   | `timecapsule-dev-alb-sg`       |

В тексте задания 5 образ назван `timecapsule-dev-app-image`, а в таблице имён `timecapsule-dev-app-lab6`. Я взял имя из
таблицы, как образ `timecapsule-dev-app-lab2` в ЛР3.

### Задание 4. Сессии в DynamoDB

![table](screenshots/15a-sessions-table.png)
![table ttl](screenshots/15b-sessions-table.png)
Ключ `id`, режим `On-demand`, TTL по атрибуту `expires`.

Политика `timecapsule-dev-app-sessions` (номер аккаунта скрыт), подключена к роли `timecapsule-dev-app-role`:

```json
{
  "Version": "2012-10-17",
  "Statement": [
    {
      "Sid": "ReadWriteSessions",
      "Effect": "Allow",
      "Action": [
        "dynamodb:GetItem",
        "dynamodb:PutItem",
        "dynamodb:UpdateItem",
        "dynamodb:DeleteItem"
      ],
      "Resource": "arn:aws:dynamodb:eu-central-1:<ACCOUNT_ID>:table/timecapsule-dev-sessions"
    }
  ]
}
```

![role](screenshots/16-sessions-role.png)

Изменения в коде. `start_session()` в `src/bootstrap.php` регистрирует обработчик DynamoDB, если в `.env` задано
`SESSION_TABLE`:

```php
$table = config('SESSION_TABLE');
if ($table !== null) {
    $client = new Aws\DynamoDb\DynamoDbClient(['region' => config('AWS_REGION', 'eu-central-1')]);
    Aws\DynamoDb\SessionHandler::fromClient($client, ['table_name' => $table])->register();
} else {
    session_save_path(ROOT_DIR . '/storage/sessions');
}
```

Без этой переменной сессии остаются файлами, так приложение работает локально в Docker. Обработчик входит в
`aws/aws-sdk-php`, новых пакетов не нужно. Выпуск как раньше: `git push`, затем `ssh app ./deploy.sh`.

![session item](screenshots/17-session-item.png)
После входа в таблице появился элемент с тем же идентификатором, что в cookie `timecapsule_session`.

### Задание 5. Приложение в группе Auto Scaling

![ami](screenshots/18-ami.png)
Образ снят с `app-server` после выпуска версии с сессиями в DynamoDB.

![alb sg](screenshots/19a-web-sg.png)
![web sg](screenshots/19b-web-sg.png)
HTTP к серверам приложения теперь только от балансировщика. В базу их по-прежнему пускает `timecapsule-dev-web-sg`.

![launch template](screenshots/20a-app-lt.png)
![launch template details](screenshots/20b-app-lt.png)
![asg](screenshots/21-app-asg.png)
Балансировщик и группа настроены как в Части 1, проверка идёт на `/health` приложения.

![targets healthy](screenshots/22-app-targets-healthy.png)

![eip released](screenshots/23-eip-released.png)
![app-server stopped](screenshots/23b-eip-released.png)
`app-server` остановлен, его Elastic IP освобождён. Два оставшихся адреса принадлежат балансировщику, AWS создаёт их сам.

![served by 1](screenshots/24a-served-by-1.png)
![served by 2](screenshots/24b-served-by-2.png)
Я вошёл один раз. При обновлении страницы сервер в `Served by` меняется, а вход сохраняется.

### Задание 6. Нагрузка на приложение

Нагрузка шла по DNS-имени балансировщика с 16:47 до 17:01, с 16:51 в два окна.

![app metric](screenshots/25-app-alarm.png)
![app activity](screenshots/26-app-activity.png)

| Время | Что произошло |
|---|---|
| 16:52 | метрика 190 при цели 50, `AlarmHigh` в `ALARM`, группа запустила два сервера, 2 → 4 |
| 17:18 | `AlarmLow` в `ALARM`, через 17 минут после конца нагрузки |
| 17:18, 17:19 | группа удаляла по одному серверу: 4 → 3 → 2 |
| 17:25 | последний лишний сервер удалён |

Страницы приложения тяжелее страницы nginx, поэтому запросов меньше, чем в Части 1.

![new server](screenshots/27-app-new-server.png)
Во время нагрузки я создал капсулу `lab6`. Страница пришла с нового сервера `ip-10-7-0-44`, вход сохранился.

![after scale in](screenshots/28-app-after-scale-in.png)
Капсула на месте. Страницу отдал `ip-10-7-0-131`, ни одного из дневных серверов уже нет. Скрин снят ночью, сессия к
тому времени истекла, поэтому вход новый.

Ночью расписание из ЛР5 остановило базу, а группу я ещё не удалил. `/health` стал отвечать 500, и группа начала по кругу
заменять «неисправные» серверы. Я приостановил у группы `HealthCheck` и `ReplaceUnhealthy` и запустил базу. Отсюда
вывод: группу нужно удалять до остановки базы.

### Завершение работы

![final](screenshots/29-final.png)
Группа и балансировщик удалены. Таблица, политика, образ и шаблон остались.

## 3. Архитектура

![Архитектура](architecture.png)

Пользователи открывают DNS-имя балансировщика. Он передаёт запросы исправным серверам группы Auto Scaling, которая
держит 2–4 сервера в двух зонах. Сессии лежат в DynamoDB, вложения в S3, данные в RDS. Тревоги CloudWatch по
`RequestCountPerTarget` меняют размер группы.

Решение о хранении сессий: [ADR-0005](../adr/0005-session-storage.md).

## 4. Ответы на вопросы из заданий

**Задание 1. Какой ответ вернул балансировщик и почему? Зачем ему подсети в двух зонах?**
`503 Service Temporarily Unavailable`: в целевой группе ещё нет ни одной цели, запрос некуда отправить. Подсети в двух
зонах нужны, чтобы балансировщик работал при отказе одной зоны: в каждой зоне стоит свой узел.

**Задание 2. Чем группа Auto Scaling отличается от целевой группы? Почему в шаблоне нет подсети?**
Целевая группа — это список серверов, куда балансировщик шлёт запросы, и их проверка. Серверы она не создаёт. Группа
Auto Scaling запускает и удаляет серверы и регистрирует их в целевой группе. Подсеть выбирает группа, чтобы делить
серверы поровну между зонами. Подсеть в шаблоне привязала бы все серверы к одной зоне.

**Задание 3. Сколько серверов запустила группа и почему не больше четырёх? Почему метрика упала после запуска новых
серверов? Почему группа добавляет серверы быстрее, чем убирает?**
Два, всего стало четыре. Нужно было больше, но четыре — максимум группы. Метрика — это все запросы, делённые на число
серверов. Серверов стало вдвое больше, и метрика упала вдвое: 225 → 116–127.
`AlarmHigh` срабатывает через 3 минуты выше 50, `AlarmLow` через 15 минут ниже 37,5. Нехватка серверов сразу замедляет
ответы, а лишний сервер стоит пару центов в час. Медленное уменьшение не даёт группе удалять и снова запускать серверы
при коротком спаде нагрузки.

**Задание 4. Почему сессии нельзя оставить в файлах, когда серверов несколько? Зачем Node.js нужен
`initialized: true`?**
Файл сессии есть только на одном сервере. Следующий запрос может попасть на другой сервер, и там пользователь не
залогинен. При удалении сервера файлы пропадают. Без `initialized: true` библиотека `connect-dynamodb` при старте
проверяет и создаёт таблицу, а политика этого не разрешает. Обработчику PHP такая настройка не нужна.

**Задание 5. Почему Elastic IP больше не нужен? Почему у всех серверов группы одинаковые `.env` и секреты? Что станет с
проверкой `/health`, если базу остановить?**
Пользователи заходят по DNS-имени балансировщика, а серверы группы появляются и исчезают. `.env` одинаковый, потому что
он часть образа, а любой сервер должен обработать любой запрос. Если базу остановить, `/health` отвечает 500, все цели
становятся `unhealthy`, и группа по кругу заменяет серверы. Это и случилось ночью (см. задание 6).

**Задание 6. Пришлось ли входить заново, когда группа добавляла или удаляла серверы? Почему?**
Нет. Сессия лежит в DynamoDB, и любой сервер находит её по cookie.

## 5. Контрольные вопросы

**1. Как проходит запрос от браузера до базы и таблицы сессий?**
Браузер → узел балансировщика → исправный сервер группы (nginx, PHP). PHP читает сессию из DynamoDB с ключами роли,
затем идёт в RDS по `db.timecapsule.internal`. В конце запроса сессия сохраняется, ответ идёт назад через балансировщик.

**2. Чем проверка балансировщика отличается от проверки группы Auto Scaling?**
Балансировщик проверяет `/health` и просто перестаёт слать запросы неисправному серверу. Группа по умолчанию смотрит
только на состояние EC2, а с проверками ELB ещё и на результат балансировщика. Неисправный сервер она удаляет и
запускает новый.

**3. Что произойдёт при отказе зоны `eu-central-1a`?**
Балансировщик и группа продолжат работать во второй зоне, сессии и файлы не пропадут. Но база RDS стоит только в
`eu-central-1a`, поэтому приложение остановится, пока не включат Multi-AZ.

## 6. Вывод

Балансировщик распределял запросы между серверами в двух зонах. Группа под нагрузкой выросла до максимума и через
20–25 минут после неё вернулась к двум серверам. Сессии переехали в DynamoDB, поэтому любой сервер обслуживает любого
пользователя. Слабое место осталось в базе: она работает в одной зоне.

## 7. Источники

1. Задание лабораторной работы №6.
2. Application Load Balancers: https://docs.aws.amazon.com/elasticloadbalancing/latest/application/
3. Health checks for target groups: https://docs.aws.amazon.com/elasticloadbalancing/latest/application/target-group-health-checks.html
4. Amazon EC2 Auto Scaling User Guide: https://docs.aws.amazon.com/autoscaling/ec2/userguide/
5. Target tracking scaling policies: https://docs.aws.amazon.com/autoscaling/ec2/userguide/as-scaling-target-tracking.html
6. Health checks for instances in an Auto Scaling group: https://docs.aws.amazon.com/autoscaling/ec2/userguide/ec2-auto-scaling-health-checks.html
7. DynamoDB Time to Live: https://docs.aws.amazon.com/amazondynamodb/latest/developerguide/TTL.html
8. DynamoDB session handler (AWS SDK for PHP): https://docs.aws.amazon.com/sdk-for-php/v3/developer-guide/service_dynamodb-session-handler.html
9. Amazon DynamoDB pricing: https://aws.amazon.com/dynamodb/pricing/
