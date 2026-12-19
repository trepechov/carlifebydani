# EV News duplicate-story analysis — tabs 08.12, 15.12, 22.12 (2026)

Run 2026-12-17 on the production sheet (read-only export). 3 tabs x 100 articles = 300 articles.

## Method
Titles/summaries of all 300 rows read and clustered by hand: **same specific event or announcement** reported by different outlets (different URL and title). Same brand/model alone does not count. `FIRST` = earliest `pub_date`; same-day ties broken by the lower sheet row (rows are rank-ordered, not chronological, so same-day order is a guess).

## Result
| Tab | Articles | In a dup cluster | Redundant copies (not first) |
|---|---|---|---|
| 08.12 | 100 | 19 | 10 |
| 15.12 | 100 | 13 | 7 |
| 22.12 (still collecting) | 100 | 23 | 14 |
| **Total** | **300** | **55** | **31 (10.3%)** |

- 24 clusters: 16 pairs, 8 triples. Largest copy count = 3.
- 4 clusters span two tabs (Tesla FSD China, Model Y L price, BYD Flash UK, Polestar 4 review) — the same story re-appears 3-9 days later; URL dedup cannot catch it.
- Only 5 of the 31 redundant copies sit in rows 2-21 (the part the user keeps after the manual top-20 trim), so most dups are in the tail but 1 in 6 is in the visible top.
- Not counted (conservative): follow-ups and reactions, e.g. Tesla stock -10% after the merger collapse, Rivian Point-to-Point "won't stop for emergency vehicles", Stellantis stock drop after the plant-halt news, Nio battery-swap price hike + defence, BYD Ti7 UK debut vs UK+Mexico launch, BMW i3 EPA range vs "400+ miles" piece, House ban vote vs Rand Paul block. Including these would push the rate to ~13%.
- Repeat pattern: InsideEVs publishes 2 pieces on the same award/event (Editors' Choice) and electrek/eletric-vehicles/arenaev/insideevs cover the same Tesla/Lucid/Rivian news within a day.

## Clusters (FIRST = keep; dup = redundant)
| # | Story | Role | Tab/row | pub_date | Source | Title |
|---|---|---|---|---|---|---|
| 1 | Tesla–SpaceX merger talks collapse | **FIRST** | 08.12 r23 | 2026-12-07 | eletric-vehicles | Tesla прекрати преговорите за сливане със SpaceX заради несъгласие по оценката, акциите се |
| 1 |  | dup | 08.12 r28 | 2026-12-07 | arenaev | Tesla и SpaceX: мега-сливането е отменено |
| 1 |  | dup | 08.12 r36 | 2026-12-07 | insideevs | Tesla и SpaceX се отказаха от планираното сливане в САЩ |
| 2 | Lucid Gravity GT-S first drives / launch | **FIRST** | 08.12 r20 | 2026-12-07 | electrek.co | Lucid Gravity GT-S с 1070 к.с. е красив семеен суперкар |
| 2 |  | dup | 08.12 r21 | 2026-12-07 | slashgear | Lucid Gravity GT-S: първо шофиране на електрическа супервана с миниван интериор |
| 2 |  | dup | 08.12 r51 | 2026-12-07 | insideevs | Lucid Gravity GT-S е новият флагман на Lucid за $125,900 |
| 3 | Audi E7X Level 3 in China | **FIRST** | 08.12 r12 | 2026-12-07 | eletric-vehicles | Audi E7X получава разрешение за Level 3 автономно шофиране в Китай |
| 3 |  | dup | 08.12 r41 | 2026-12-07 | arenaev | Audi стартира тестове на Level 3 ADAS в Шанхай на електрическия SUV E7X |
| 4 | BYD Flash/Megawatt charging at -22°F | **FIRST** | 08.12 r3 | 2026-12-07 | insideevs | BYD's Megawatt Chargers заредиха четири EV в Китай за 12 минути при -22°F |
| 4 |  | dup | 08.12 r31 | 2026-12-07 | electrek.co | BYD доказва, че Flash Charging е game-changer дори с EV при -22°F |
| 5 | Factorial adds 6th OEM to Solstice | **FIRST** | 08.12 r73 | 2026-12-05 | arenaev | Factorial Energy добавя шестия автомобилен гигант към портфейла си от Solstice solid-state |
| 5 |  | dup | 08.12 r50 | 2026-12-07 | chargedevs | Factorial Energy подписва споразумение за съвместна разработка с топ 10 автомобилостроител |
| 6 | GM brake-heat cabin heating patent | **FIRST** | 08.12 r8 | 2026-12-07 | electrek.co | GM патент за отопление на кабината чрез топлината от спирачките |
| 6 |  | dup | 08.12 r15 | 2026-12-07 | insideevs | GM използва топлина от спирачките за увеличаване на зимния пробег на EV |
| 7 | Tesla HW3 -> FSD transfer discount | **FIRST** | 08.12 r92 | 2026-12-04 | eletric-vehicles | Tesla Hardware 3 собственици могат да прехвърлят FSD в нови автомобили с отстъпка, казва М |
| 7 |  | dup | 08.12 r98 | 2026-12-04 | arenaev | Елон Мъск обяви дисконт за HW3 собственици на Tesla за прехвърляне на FSD към по-нова кола |
| 8 | Tesla FSD China launch incidents | **FIRST** | 08.12 r18 | 2026-12-07 | eletric-vehicles | Tesla FSD преминал на червен сигнал и се закачил за ограда по време на първите китайски те |
| 8 |  | dup | 08.12 r47 | 2026-12-07 | electrek.co | Tesla’s Full Self-Driving в Китай: вирусна тема заради инциденти при старта |
| 8 |  | dup | 15.12 r59 | 2026-12-13 | slashgear | Tesla активира 'Full Self-Driving' в Китай и колите вече се сблъскват |
| 9 | Tesla FSD EU approval vote | **FIRST** | 22.12 r34 | 2026-12-16 | arenaev | Tesla Assisted Driving одобрен за целия ЕС |
| 9 |  | dup | 22.12 r81 | 2026-12-16 | eletric-vehicles | Tesla FSD: ЕС гласуването сочи Румъния като единствения въздържал се |
| 10 | Tesla driverless-testing permit California | **FIRST** | 22.12 r41 | 2026-12-16 | electrek.co | Tesla подава молба за разрешение за тестове без водач в Калифорния |
| 10 |  | dup | 22.12 r42 | 2026-12-16 | eletric-vehicles | Tesla търси разрешително за тестове на роботакси без водачи в Калифорния |
| 10 |  | dup | 22.12 r72 | 2026-12-16 | insideevs | Tesla подава заявление за тестове без шофьор в Калифорния за Robotaxi |
| 11 | Tesla Model Y L US price $63,990 | **FIRST** | 08.12 r68 | 2026-12-05 | eletric-vehicles | Tesla Model Y L в САЩ поскъпва с 2 000 долара до $63 990 |
| 11 |  | dup | 15.12 r48 | 2026-12-14 | electrek.co | Tesla Model Y L в САЩ с цена $63,990 и доставки между март и май 2027 |
| 12 | TÜV report: Model 3/Y worst | **FIRST** | 15.12 r2 | 2026-12-13 | slashgear | Tesla Model Y зае последно място в списък за дефектност според TÜV SÜD |
| 12 |  | dup | 15.12 r32 | 2026-12-14 | insideevs | Tesla Model 3 и Model Y са най-лошо оценени според TÜV Report 2027 в Германия |
| 13 | Lucid Air recall 27,826 | **FIRST** | 15.12 r84 | 2026-12-11 | eletric-vehicles | Lucid подава най-голямата си рекол в САЩ до момента за 27 826 Air седани |
| 13 |  | dup | 15.12 r7 | 2026-12-14 | insideevs | Lucid Air: рекол на 27 826 автомобила в САЩ заради дефектен въздушен възглавник за пътника |
| 13 |  | dup | 15.12 r37 | 2026-12-14 | electrek.co | Lucid Motors обяви повик за ремонт на 27 826 Lucid Air в САЩ |
| 14 | Rivian D2 robotaxi / Autonomy Day | **FIRST** | 15.12 r87 | 2026-12-11 | arenaev | Rivian представя D2 robotaxi и Point to Point софтуер, които оказват натиск върху Tesla |
| 14 |  | dup | 15.12 r69 | 2026-12-12 | insideevs | Rivian представя първия robotaxi и Universal Hands-Free функция |
| 15 | Rivian Point-to-Point rollout | **FIRST** | 22.12 r30 | 2026-12-16 | insideevs | Rivian стартира разгръщане на Point-to-Point помощ за водача в САЩ |
| 15 |  | dup | 22.12 r90 | 2026-12-16 | eletric-vehicles | Rivian стартира Point to Point rollout за избрани собственици в Калифорния и Флорида |
| 16 | Nio–Chery–JAC joint venture | **FIRST** | 15.12 r83 | 2026-12-11 | eletric-vehicles | Nio и Chery формират EV съвместно предприятие с JAC според регулаторен документ |
| 16 |  | dup | 15.12 r70 | 2026-12-12 | eletric-vehicles | Nio, Chery и JAC преобразуват съвместното си предприятие в компания; 15% дял остава без им |
| 17 | BYD first Flash charger UK (Manchester) | **FIRST** | 15.12 r22 | 2026-12-14 | eletric-vehicles | BYD стартира 1 500-kW Flash зареждане във Великобритания в Манчестър |
| 17 |  | dup | 22.12 r100 | 2026-12-15 | electrek.co | BYD пуска 5-минутни бързи зарядни в Обединеното кралство |
| 18 | Mercedes GLC EV InsideEVs Editors' Choice | **FIRST** | 22.12 r32 | 2026-12-16 | insideevs | Mercedes-Benz GLC 400 Electric е InsideEVs Editors' Choice |
| 18 |  | dup | 22.12 r48 | 2026-12-16 | insideevs | Mercedes-Benz GLC EV е избран за InsideEVs Editors' Choice |
| 19 | Mercedes-AMG GLC 53 reveal | **FIRST** | 22.12 r28 | 2026-12-16 | thedriven.io | Mercedes-AMG представя GLC 53 електрически SUV с 500 kW и пробег 621 км |
| 19 |  | dup | 22.12 r38 | 2026-12-16 | insideevs | Mercedes-AMG GLC 53 с 671 к.с. и две скорости |
| 19 |  | dup | 22.12 r39 | 2026-12-16 | arenaev | Електрическият Mercedes-AMG GLC 53 получава 'fake gears' от AMG C53 и добавя премиум SUV |
| 20 | BMW iX3 100,000th built (Debrecen) | **FIRST** | 22.12 r54 | 2026-12-16 | insideevs | BMW е построил 100 000 iX3 EV в новия завод в Дебрецен, Унгария |
| 20 |  | dup | 22.12 r60 | 2026-12-16 | eletric-vehicles | BMW iX3 достигна 100 000-ия си екземпляр в завода в Дебрецен, Унгария |
| 20 |  | dup | 22.12 r82 | 2026-12-16 | electrek.co | BMW не може да произведе новия iX3 толкова бързо след рекорден старт |
| 21 | BMW iX3 InsideEVs Editors' Choice | **FIRST** | 22.12 r75 | 2026-12-16 | insideevs | BMW iX3 е сред победителите в 2027 InsideEVs Editors' Choice |
| 21 |  | dup | 22.12 r88 | 2026-12-16 | insideevs | BMW iX3 е Editors' Choice на InsideEVs заради пробега |
| 22 | Denza Z Nürburgring record | **FIRST** | 22.12 r4 | 2026-12-17 | eletric-vehicles | Denza Z поставя Nürburgring Nordschleife EV рекорд, изпреварвайки Porsche Taycan с 4,6 сек |
| 22 |  | dup | 22.12 r17 | 2026-12-17 | electrek.co | BYD Denza Z взема обратно рекорда за Nürburgring в производствен EV с време 6:50.964 |
| 23 | Lucid comms chief Nick Twork leaves | **FIRST** | 22.12 r69 | 2026-12-16 | eletric-vehicles | Lucid напуска главният директор по комуникациите Nick Twork пет месеца след промоцията му  |
| 23 |  | dup | 22.12 r14 | 2026-12-17 | eletric-vehicles | Lucid: Ник Творк става вицепрезидент по комуникациите в Университета на Мичиган |
| 24 | Polestar 4 review (The Driven x2) | **FIRST** | 15.12 r89 | 2026-12-11 | thedriven.io | Polestar 4 SUV: По-практичен, със същата цена и завръщане на задното стъкло |
| 24 |  | dup | 22.12 r68 | 2026-12-16 | thedriven.io | Polestar 4 SUV преглед: The Driven оценява практичността и стила на Polestar 4 |
