const calendar = () => {
    return {
        calendarItem: {},
        height: 0,
        parseDateTime(event, locale, property) {
            const dateTime = new Date(event.start);
            let config = null;
            if (event.is_all_day === true) {
                config = {
                    year: 'numeric',
                    month: '2-digit',
                    day: '2-digit',
                };
            } else {
                config = {
                    year: 'numeric',
                    month: '2-digit',
                    day: '2-digit',
                    hour: '2-digit',
                    minute: '2-digit',
                };
            }

            return dateTime.toLocaleString(locale, config);
        },
        calendarClick(calendar) {
            this.calendarId = calendar.id;
            this.calendarItem = calendar;
        },
        getFolderTree() {
            return Alpine.$data(
                this.$wire.$el.querySelector('[x-data^="folder_tree"]'),
            );
        },
        async saveCalendar() {
            const success = await this.$wire.saveCalendar();

            if (!success) {
                return false;
            }

            let calendarObj = JSON.parse(
                JSON.stringify(await this.$wire.calendarToCalendarObject()),
            );
            calendarObj.parentId ??= 'my-calendars';

            if (calendarObj.isNew) {
                // Add new calendar
                if (!calendarObj.is_group) {
                    // Add calendar as event source
                    this.calendar.addEventSource(calendarObj);
                } else {
                    calendarObj.children = [];
                }

                this.getFolderTree().addFolder(
                    this.getFolderTree().getNodeById(calendarObj.parentId),
                    calendarObj,
                );
            } else {
                this.getFolderTree().updateNode(calendarObj);
            }

            return true;
        },
        deleteCalendar() {
            this.calendar.getEventSourceById(this.calendarItem.id)?.remove();

            this.getFolderTree().removeNode(this.calendarItem.id);

            $tsui.close.modal('calendar-modal');
        },
        saveEvent() {
            this.$wire.saveEvent(this.$wire.calendarEvent).then((event) => {
                if (event === false) {
                    return false;
                }

                if (event instanceof Array) {
                    event
                        .map((item) => String(item.id).split('|')[0])
                        .map(this.mapDatesToUtc)
                        .filter(
                            (value, index, self) =>
                                self.indexOf(value) === index,
                        )
                        .forEach((id) => {
                            this.calendar
                                .getEvents()
                                .filter(
                                    (filter) =>
                                        filter.id.split('|')[0] === String(id),
                                )
                                .forEach((e) => e.remove());
                        });

                    event.forEach((e) => {
                        this.calendar.addEvent(
                            e,
                            this.calendar.getEventSourceById(e.calendar_id),
                        );
                    });
                } else {
                    this.calendar.getEventById(event.id)?.remove();
                    this.calendar.addEvent(
                        this.mapDatesToUtc(event),
                        this.calendar.getEventSourceById(event.calendar_id),
                    );
                }

                $tsui.close.modal('calendar-event-modal');
            });
        },
        setDateTime(type, event) {
            let id = 'calendar-event-';
            let date =
                event.target.parentNode.parentNode.parentNode.parentNode.parentNode.querySelector(
                    `#${id + type}-date`,
                ).value;

            let time = '00:00:00';
            if (!this.$wire.event.is_all_day) {
                time =
                    event.target.parentNode.parentNode.parentNode.parentNode.parentNode.querySelector(
                        `#${id + type}-time`,
                    ).value;
            }

            let dateTime = dayjs(date + ' ' + time);
            if (this.$wire.event.is_all_day) {
                dateTime = dateTime.utc(true);
            }

            if (type === 'start') {
                this.$wire.$set('event.start', dateTime.format());
            } else {
                this.$wire.$set('event.end', dateTime.format());
            }
        },
        mapDatesToUtc(event) {
            if (event.allDay) {
                let start = dayjs(event.start).utc(true).startOf('day');
                let end = dayjs(event.end).utc(true).startOf('day');

                event.start = start.format();
                event.end = start.isSame(end, 'day')
                    ? end.format()
                    : end.add(1, 'day').format();
            } else {
                if (event.base_start) {
                    event.start = dayjs(event.start).utc(true);

                    let diff =
                        dayjs(event.base_start).utc(true).local().utcOffset() -
                        event.start.local().utcOffset();

                    if (diff !== 0) {
                        event.start = event.start.add(diff, 'minute');
                    }

                    event.start = event.start.format();
                } else {
                    event.start = dayjs(event.start).utc(true).format();
                }

                if (event.base_end) {
                    event.end = dayjs(event.end).utc(true);

                    let diff =
                        dayjs(event.base_end).utc(true).local().utcOffset() -
                        event.end.local().utcOffset();

                    if (diff !== 0) {
                        event.end = event.end.add(diff, 'minute');
                    }

                    event.end = event.end.format();
                } else {
                    event.end = dayjs(event.end).utc(true).format();
                }
            }

            event.repeat_end = event.repeat_end
                ? dayjs(event.repeat_end).utc(true).format()
                : null;

            return event;
        },
        deleteEvent(event) {
            if (event === false) {
                return false;
            }

            switch (true) {
                case event.repetition === null:
                    this.calendar.getEventById(event.id)?.remove();
                    break;
                case event.confirmOption === 'this':
                    this.calendar
                        .getEventById(event.id + '|' + event.repetition)
                        ?.remove();
                    break;
                case event.confirmOption === 'future':
                case event.confirmOption === 'all':
                    this.calendar
                        .getEvents()
                        .filter((e) => {
                            const split = e.id.split('|');
                            if (event.confirmOption === 'future') {
                                return (
                                    split[0] === String(event.id) &&
                                    split[1] >= event.repetition
                                );
                            } else {
                                return split[0] === String(event.id);
                            }
                        })
                        .forEach((e) => e.remove());
                    break;
            }

            $tsui.close.modal('calendar-event-modal');
        },
        calendar: null,
        config: {},
        calendarId: null,
        calendars: [],
        calendarEvent: {},
        dispatchCalendarEvents(eventName, params) {
            const eventNameKebap = eventName
                .replace(/([a-z0-9]|(?=[A-Z]))([A-Z])/g, '$1-$2')
                .toLowerCase();
            params = { ...params, ...{ trigger: eventNameKebap } };
            this.$wire.dispatch(`calendar-${eventNameKebap}`, params);
        },
        getCalendarEventSources() {
            this.traverseCalendars(this.calendars, (calendar) => {
                // Set `calendarId` for the first encountered calendar
                if (
                    this.calendarItem &&
                    Object.keys(this.calendarItem).length === 0
                ) {
                    this.calendarItem = calendar;
                }

                this.assignEventsFetcher(calendar);
            });

            return this.calendars;
        },
        toggleEventSource(calendar) {
            const calendarEventSource = this.calendar.getEventSourceById(
                calendar.id,
            );
            if (calendarEventSource) {
                this.hideEventSource(calendar, false);
            } else {
                this.showEventSource(calendar, false);
            }

            this.dispatchCalendarEvents(
                'toggleEventSource',
                this.calendar
                    .getEventSources()
                    .map((source) => source.internalEventSource),
            );
        },
        changedHeight() {
            this.height =
                this.$el.parentNode.offsetHeight - this.$el.offsetTop - 2;
        },
        _pendingRequests: {},
        assignEventsFetcher(calendar) {
            const calendarId = calendar.id;
            const self = this;

            calendar.events = (info, successCallback) => {
                // Abort previous request for this calendar
                self._pendingRequests[calendarId]?.abort();
                const controller = new AbortController();
                self._pendingRequests[calendarId] = controller;
                calendar.isLoading = true;

                const componentSnapshot =
                    self.$wire.__instance?.snapshotEncoded || null;

                axios
                    .post(
                        '/calendar-events',
                        {
                            info: info,
                            calendar: calendar,
                            componentSnapshot: componentSnapshot,
                        },
                        { signal: controller.signal },
                    )
                    .then((response) => {
                        successCallback(response.data.map(self.mapDatesToUtc));
                    })
                    .catch((error) => {
                        if (!axios.isCancel(error)) {
                            throw error;
                        }
                    })
                    .finally(() => {
                        calendar.isLoading = false;
                        delete self._pendingRequests[calendarId];
                    });
            };
        },
        showEventSource(calendar) {
            if (!calendar.events) {
                this.assignEventsFetcher(calendar);
            }

            this.calendar.addEventSource(calendar);
        },
        hideEventSource(calendar) {
            this._pendingRequests[calendar.id]?.abort();
            delete this._pendingRequests[calendar.id];
            calendar.isLoading = false;
            this.calendar.getEventSourceById(calendar.id)?.remove();
        },
        init() {
            Promise.all([
                this.$wire.getCalendars().then((calendars) => {
                    this.calendars = calendars;
                }),
                this.$wire.getConfig().then((config) => {
                    this.config = config;
                }),
            ]).then(() => {
                this.initCalendar();
            });
        },
        flattenCalendars(calendars, parentPath = '') {
            let result = [];

            for (const calendar of calendars) {
                // Create a copy of the calendar object to avoid modifying the original
                const calendarCopy = { ...calendar };

                // Create the path for this calendar
                const currentPath = parentPath
                    ? `${parentPath} -> ${calendar.name}`
                    : calendar.name;

                // Add the path to the calendar copy
                calendarCopy.displayName = currentPath;

                // Add the modified calendar to the result
                result.push(calendarCopy);

                // If this calendar has children, recursively flatten them with the updated path
                if (
                    calendar.children &&
                    Array.isArray(calendar.children) &&
                    calendar.children.length > 0
                ) {
                    result = result.concat(
                        this.flattenCalendars(calendar.children, currentPath),
                    );
                }
            }

            return result;
        },
        initCalendar() {
            let calendarEl = this.$el.querySelector('[calendar]');

            let defaultConfig = {
                plugins: [
                    dayGridPlugin,
                    timeGridPlugin,
                    listPlugin,
                    interactionPlugin,
                    classicThemePlugin,
                ],
                locales: allLocales,
                // v7 hashes its own class names, so expose stable hooks for the
                // application stylesheet and the calendar-week title suffix below.
                viewClass: 'fc-view',
                toolbarTitleClass: 'fc-toolbar-title',
                headerToolbarClass: 'fc-header-toolbar',
                dayHeaderClass: 'fc-day-header',
                blockEventClass: 'fc-block-event',
                initialView: 'dayGridMonth',
                slotDuration: '00:15:00',
                initialDate: new Date(),
                editable: true,
                selectable: true,
                selectMirror: true,
                dayMaxEvents: true,
                eventSources: [],
                lazyFetching: true,
                progressiveEventRendering: true,
                select: (selectionInfo) => {
                    this.dispatchCalendarEvents('select', selectionInfo);
                },
                unselect: (jsEvent, view) => {
                    this.dispatchCalendarEvents('unselect', { jsEvent, view });
                },
                dateClick: (dateClickInfo) => {
                    dateClickInfo.view.dateEnv.timeZone =
                        Intl.DateTimeFormat().resolvedOptions().timeZone;
                    this.dispatchCalendarEvents('dateClick', dateClickInfo);
                },
                viewDidMount: (viewDidMountInfo) => {
                    this.dispatchCalendarEvents(
                        'viewDidMount',
                        viewDidMountInfo,
                    );
                },
                eventDidMount: (eventDidMountInfo) => {
                    this.dispatchCalendarEvents(
                        'eventDidMount',
                        eventDidMountInfo,
                    );
                },
                eventClick: (eventClickInfo) => {
                    this.dispatchCalendarEvents('eventClick', eventClickInfo);
                },
                eventMouseEnter: (eventMouseEnterInfo) => {
                    this.dispatchCalendarEvents(
                        'eventMouseEnter',
                        eventMouseEnterInfo,
                    );
                },
                eventMouseLeave: (eventMouseLeaveInfo) => {
                    this.dispatchCalendarEvents(
                        'eventMouseLeave',
                        eventMouseLeaveInfo,
                    );
                },
                eventDragStart: (eventDragStartInfo) => {
                    this.dispatchCalendarEvents(
                        'eventDragStart',
                        eventDragStartInfo,
                    );
                },
                eventDragStop: (eventDragStopInfo) => {
                    this.dispatchCalendarEvents(
                        'eventDragStop',
                        eventDragStopInfo,
                    );
                },
                eventDrop: (eventDropInfo) => {
                    this.dispatchCalendarEvents('eventDrop', eventDropInfo);
                },
                eventResizeStart: (eventResizeStartInfo) => {
                    this.dispatchCalendarEvents(
                        'eventResizeStart',
                        eventResizeStartInfo,
                    );
                },
                eventResizeStop: (eventResizeStopInfo) => {
                    this.dispatchCalendarEvents(
                        'eventResizeStop',
                        eventResizeStopInfo,
                    );
                },
                eventResize: (eventResizeInfo) => {
                    this.dispatchCalendarEvents('eventResize', eventResizeInfo);
                },
                drop: (dropInfo) => {
                    this.dispatchCalendarEvents('drop', dropInfo);
                },
                eventReceive: (eventReceiveInfo) => {
                    this.dispatchCalendarEvents(
                        'eventReceive',
                        eventReceiveInfo,
                    );
                },
                eventLeave: (eventLeaveInfo) => {
                    this.dispatchCalendarEvents('eventLeave', eventLeaveInfo);
                },
                eventAdd: (eventAddInfo) => {
                    this.dispatchCalendarEvents('eventAdd', eventAddInfo);
                },
                eventChange: (eventChangeInfo) => {
                    this.dispatchCalendarEvents('eventChange', eventChangeInfo);
                },
                eventRemove: (eventRemoveInfo) => {
                    this.dispatchCalendarEvents('eventRemove', eventRemoveInfo);
                },
                eventsSet: (eventsSetInfo) => {
                    this.dispatchCalendarEvents('eventsSet', eventsSetInfo);
                },
                datesSet: (info) => {
                    const titleEl =
                        calendarEl.querySelector('.fc-toolbar-title');
                    if (titleEl) {
                        const start = dayjs(info.view.currentStart);
                        const currentEnd = dayjs(info.view.currentEnd);
                        const end =
                            currentEnd.diff(start, 'day') > 1
                                ? currentEnd.subtract(1, 'day')
                                : start;

                        const startWeek = start.isoWeek();
                        const endWeek = end.isoWeek();

                        const cw = calendarWeekAbbreviation || 'CW';
                        const cwText =
                            startWeek === endWeek
                                ? `(${cw} ${startWeek})`
                                : `(${cw} ${startWeek}\u2013${endWeek})`;

                        let cwSpan = titleEl.querySelector('.fc-cw-suffix');
                        if (!cwSpan) {
                            cwSpan = document.createElement('span');
                            cwSpan.className = 'fc-cw-suffix';
                            titleEl.appendChild(cwSpan);
                        }
                        cwSpan.textContent = ' ' + cwText;
                    }

                    this.dispatchCalendarEvents('datesSet', info);
                },
                eventContent(info) {
                    let eventContent = document.createElement('div');
                    eventContent.className =
                        'flex gap-1 justify-between px-1 w-full';

                    // Left side container for badge and title
                    let leftContent = document.createElement('div');
                    leftContent.className =
                        'flex gap-1 items-center min-w-0 flex-1';

                    // Color badge/indicator
                    if (!info.event.allDay) {
                        let calendarBadge = document.createElement('div');
                        calendarBadge.className =
                            'size-3 rounded-full shrink-0';
                        calendarBadge.style.backgroundColor = info.color;
                        leftContent.appendChild(calendarBadge);
                    }

                    // Title container with better overflow handling
                    let titleContainer = document.createElement('span');
                    titleContainer.className = 'truncate min-w-0 flex-1';

                    if (info.event.extendedProps.is_cancelled) {
                        titleContainer.classList.add('line-through');
                    }

                    titleContainer.textContent = info.event.title;

                    if (info.event.extendedProps.titleIcon) {
                        let titleIcon = document.createElement('i');
                        titleIcon.className = `ph ph-${info.event.extendedProps.titleIcon} mr-1`;
                        titleContainer.prepend(titleIcon);
                    }

                    leftContent.appendChild(titleContainer);

                    eventContent.appendChild(leftContent);

                    // Right side container for time and status badges
                    let rightContent = document.createElement('div');
                    rightContent.className = 'flex items-center gap-1 shrink-0';

                    // Add status badges if they exist
                    if (info.event.extendedProps.appendTitle) {
                        let statusBadges = document.createElement('div');
                        statusBadges.className = 'shrink-0 mr-1';

                        const appendTitle =
                            info.event.extendedProps.appendTitle;
                        if (typeof appendTitle === 'string') {
                            // Markup rendered by the server, e.g. the state badge
                            statusBadges.innerHTML = appendTitle;
                        } else if (
                            typeof appendTitle === 'object' &&
                            appendTitle.text
                        ) {
                            const badge = document.createElement('span');
                            badge.className = `inline-flex items-center px-2 py-0.5 rounded-md text-xs font-medium`;
                            badge.style.backgroundColor =
                                appendTitle.color || '#6b7280';
                            badge.style.color = '#ffffff';
                            badge.textContent = appendTitle.text;
                            statusBadges.appendChild(badge);
                        }

                        rightContent.appendChild(statusBadges);
                    }

                    if (!info.event.allDay && info.timeText) {
                        let timeNode = document.createElement('div');
                        timeNode.className =
                            'shrink-0 whitespace-nowrap text-xs';

                        if (info.event.extendedProps.is_cancelled) {
                            timeNode.classList.add('line-through');
                        }

                        timeNode.textContent = info.timeText;
                        rightContent.appendChild(timeNode);
                    }

                    eventContent.appendChild(rightContent);

                    return { html: eventContent.outerHTML };
                },
            };

            const {
                activeCalendars,
                showCalendars,
                calendarWeekAbbreviation,
                ...filteredConfig
            } = this.config;

            this.calendar = new Calendar(calendarEl, {
                ...defaultConfig,
                ...filteredConfig,
            });

            this.changedHeight();
            this.calendar.render();

            const allEventSources = this.getCalendarEventSources();

            this.traverseCalendars(allEventSources, (calendar) => {
                const shouldShow =
                    !this.config.activeCalendars ||
                    this.config.activeCalendars.includes(String(calendar.id));

                if (shouldShow) {
                    this.showEventSource(calendar);
                }
            });

            this.$dispatch('calendar-initialized', this.calendar);
        },
        traverseCalendars(calendars, callback) {
            calendars.forEach((calendar) => {
                callback(calendar);

                if (Array.isArray(calendar.children)) {
                    this.traverseCalendars(calendar.children, callback);
                }
            });
        },
    };
};

export default calendar;
