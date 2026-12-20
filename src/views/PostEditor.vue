<template>
	<div class="tp-page editor">
		<div v-if="loading" class="editor__loading">
			<NcLoadingIcon :size="32" />
		</div>

		<NcEmptyContent v-else-if="notFound" name="Post nicht gefunden" description="Er wurde vielleicht gelöscht. Gelöschte Posts liegen 30 Tage im Papierkorb.">
			<template #action>
				<NcButton @click="go('trash')">
					Zum Papierkorb
				</NcButton>
				<NcButton @click="go('posts')">
					Zur Liste
				</NcButton>
			</template>
		</NcEmptyContent>

		<NcEmptyContent v-else-if="store.channels.length === 0"
			name="Zuerst einen Kanal einrichten"
			description="Ein Post braucht einen Bot und einen Kanal, in den er gesendet wird.">
			<template #action>
				<NcButton variant="primary" @click="go('channels')">
					Kanal einrichten
				</NcButton>
			</template>
		</NcEmptyContent>

		<form v-else class="editor__form-root" @submit.prevent="save()">
			<header class="editor__header">
				<NcButton variant="tertiary" aria-label="Zurück zur Liste" @click="go('posts')">
					<template #icon>
						<IconBack :size="20" />
					</template>
				</NcButton>
				<input v-model="form.title"
					class="editor__title"
					type="text"
					maxlength="255"
					aria-label="Titel"
					placeholder="Titel – nur für dich sichtbar">
				<span v-if="post && approvalChannel && post.approval !== 'approved' && !isAgentDraft"
					class="editor__approval"
					:class="'editor__approval--' + post.approval">
					{{ post.approval === 'pending' ? 'Wartet auf Freigabe' : 'Abgelehnt' }}
				</span>
				<StateChip v-else-if="post" :state="post.state" :class="{ 'editor__state--dirty': dirty }" />
				<div class="editor__actions">
					<NcButton v-if="post && perms.send" :disabled="saving || sending" @click="sendNow">
						<template #icon>
							<NcLoadingIcon v-if="sending" :size="20" />
							<IconSend v-else :size="20" />
						</template>
						Jetzt senden
					</NcButton>
					<NcButton variant="primary" type="submit" :disabled="saving">
						<template #icon>
							<NcLoadingIcon v-if="saving" :size="20" />
							<IconCheck v-else :size="20" />
						</template>
						Speichern
					</NcButton>
					<NcActions>
						<NcActionButton v-if="post" close-after-click @click="duplicate">
							<template #icon>
								<IconCopy :size="20" />
							</template>
							Duplizieren
						</NcActionButton>
						<NcActionButton close-after-click @click="templateOpen = true">
							<template #icon>
								<IconTemplate :size="20" />
							</template>
							Als Vorlage speichern
						</NcActionButton>
						<NcActionButton v-if="post" close-after-click @click="versionsOpen = true">
							<template #icon>
								<IconHistory :size="20" />
							</template>
							Frühere Fassungen
						</NcActionButton>
						<NcActionButton v-if="post && perms.delete" close-after-click @click="remove">
							<template #icon>
								<IconDelete :size="20" />
							</template>
							In den Papierkorb
						</NcActionButton>
					</NcActions>
				</div>
			</header>

			<p v-if="post" class="editor__byline tp-muted">
				{{ byline }}
			</p>

			<NcNoteCard v-if="post && post.options && post.options.agent"
				:type="post.state === 'draft' || post.state === 'submitted' ? 'warning' : 'info'"
				:heading="agentHeading">
				<template v-if="post.state === 'draft' || post.state === 'submitted'">
					Ein Programm hat diesen Post im Namen von {{ post.authorName }} angelegt. Er wird erst gesendet,
					wenn ein Mensch ihn prüft und aktiviert.
					<template v-if="approvalChannel && !perms.approve">
						Nach dem Aktivieren wartet er noch auf die Freigabe.
					</template>
					<div class="editor__agent-actions">
						<NcButton variant="primary" :disabled="saving || reviewing" @click="activateDraft">
							{{ approvalChannel && perms.approve ? 'Geprüft – aktivieren und freigeben' : 'Geprüft – aktivieren' }}
						</NcButton>
					</div>
				</template>
				<template v-else>
					Angelegt von einem Programm im Namen von {{ post.authorName }}.
				</template>
			</NcNoteCard>
			<NcNoteCard v-if="others.length" type="warning" heading="Wird gerade auch bearbeitet">
				{{ othersText }} Speichert ihr beide, gewinnt nicht einfach die letzte Fassung: Wer zuerst speichert, kommt durch,
				die andere Person wird gewarnt.
			</NcNoteCard>
			<NcNoteCard v-if="staleBy" type="info" heading="Neue Fassung vorhanden">
				{{ staleBy }} hat den Post inzwischen gespeichert.
				<div class="editor__review">
					<NcButton @click="reload">
						Neu laden
					</NcButton>
					<span v-if="dirty" class="tp-muted">Deine ungespeicherten Änderungen gehen dabei verloren.</span>
				</div>
			</NcNoteCard>

			<NcNoteCard v-if="post && approvalChannel && post.approval === 'pending' && !isAgentDraft"
				type="warning"
				:heading="pendingHeading">
				<p>
					{{ post.updatedByName || post.authorName }} hat den Post zuletzt geändert. Er wird erst gesendet,
					wenn {{ (post.approvalStages || 1) > 1 ? 'alle Stufen ihn bestätigt haben' : 'jemand mit Freigaberecht ihn bestätigt' }}.
				</p>
				<ol v-if="approvalInfo && approvalInfo.stages.length > 1" class="stages">
					<li v-for="(s, i) in approvalInfo.stages"
						:key="i"
						class="stages__item"
						:class="{ 'stages__item--done': i < approvalInfo.current, 'stages__item--now': i === approvalInfo.current }">
						<span class="stages__mark" aria-hidden="true">
							<IconCheck v-if="i < approvalInfo.current" :size="14" />
							<template v-else>{{ i + 1 }}</template>
						</span>
						<span>
							<strong>{{ s.name }}</strong>
							<span class="tp-muted">
								{{ stageLine(s, i) }}
							</span>
						</span>
					</li>
				</ol>
				<div v-if="perms.approve" class="editor__review">
					<NcButton variant="primary" :disabled="dirty || reviewing" @click="approve">
						<template #icon>
							<IconCheck :size="20" />
						</template>
						{{ (post.approvalStages || 1) > 1 ? `„${post.approvalStageName}“ freigeben` : 'Freigeben' }}
					</NcButton>
					<NcButton :disabled="dirty || reviewing" @click="rejectOpen = true">
						Ablehnen
					</NcButton>
					<span v-if="dirty" class="tp-muted">Erst speichern, dann freigeben.</span>
				</div>
			</NcNoteCard>
			<NcNoteCard v-else-if="post && approvalChannel && post.approval === 'rejected'"
				type="error"
				:heading="`Abgelehnt von ${post.approvedByName}`">
				<p class="editor__note">
					{{ post.reviewNote }}
				</p>
				<p>Nach dem Ändern und Speichern wird der Post erneut zur Freigabe vorgelegt.</p>
				<div v-if="perms.approve" class="editor__review">
					<NcButton :disabled="dirty || reviewing" @click="approve">
						Doch freigeben
					</NcButton>
				</div>
			</NcNoteCard>
			<NcNoteCard v-else-if="approvalChannel && !canApproveHere" type="info">
				In diesem Kanal werden neue Posts und Änderungen erst nach einer Freigabe gesendet.
			</NcNoteCard>

			<NcNoteCard v-if="post && post.lastStatus === 'error'"
				type="error"
				:heading="post.lastRun ? `Versand am ${fmtDateTimeShort(post.lastRun, form.schedule.timezone)} fehlgeschlagen` : 'Der letzte Versand ist fehlgeschlagen'">
				{{ post.lastError }}
			</NcNoteCard>
			<NcNoteCard v-else-if="post && post.lastStatus === 'retry'" type="warning" heading="Neuer Versuch ist geplant">
				{{ post.lastError }}
			</NcNoteCard>
			<NcNoteCard v-if="channelProblem" type="error" heading="Problem mit dem Kanal">
				{{ channelProblem }}
			</NcNoteCard>
			<NcNoteCard v-if="post && post.options && post.options.repostOf" type="info">
				Dieser Post ist die automatische Wiederholung eines früheren Beitrags und verweist auf ihn.
			</NcNoteCard>

			<div class="editor__grid">
				<div class="editor__main">
					<section class="block">
						<h3 class="block__title">
							Nachricht
						</h3>
						<div class="block__row">
							<NcSelect v-model="channelOption"
								class="editor__channel"
								:options="channelOptions"
								:clearable="false"
								input-label="Kanal"
								aria-label-combobox="Kanal wählen" />
							<div class="kind" role="radiogroup" aria-label="Art des Posts">
								<button v-for="k in kinds"
									:key="k.id"
									type="button"
									role="radio"
									class="kind__item"
									:class="{ 'kind__item--on': form.options.kind === k.id }"
									:aria-checked="form.options.kind === k.id ? 'true' : 'false'"
									@click="form.options.kind = k.id">
									<component :is="k.icon" :size="18" />
									{{ k.label }}
								</button>
							</div>
						</div>
						<MessageEditor v-model="form.content"
							v-model:parse-mode="form.parseMode"
							:length="textPreview.length"
							:limit="isPoll ? 300 : 4096"
							:formatting="!isPoll"
							:placeholder-text="isPoll ? 'Wie lautet die Frage?' : 'Was soll im Kanal erscheinen?'"
							:has-media="!isPoll && (!!form.mediaPath || !!poolFile)" />

						<PollEditor v-if="isPoll" v-model="form.options.poll" />

						<div v-else class="media">
							<template v-if="form.mediaPath">
								<div class="media__file">
									<img v-if="mediaIsImage && form.mediaFileId && !thumbFailed"
										class="media__thumb"
										:src="thumbUrl"
										alt=""
										@error="thumbFailed = true">
									<span v-else class="media__icon"><IconFile :size="22" /></span>
									<span class="media__name">
										<strong>{{ mediaName }}</strong>
										<span class="tp-muted">{{ mediaLine }}</span>
									</span>
								</div>
								<label class="media__type">
									<span>Senden als</span>
									<select v-model="form.mediaType">
										<option v-for="t in mediaTypes" :key="t.id" :value="t.id">
											{{ t.label }}
										</option>
									</select>
								</label>
								<NcButton variant="tertiary" @click="pickFile">
									Andere Datei
								</NcButton>
								<NcButton variant="tertiary" @click="clearFile">
									<template #icon>
										<IconClose :size="20" />
									</template>
									Entfernen
								</NcButton>
							</template>
							<NcButton v-else @click="pickFile">
								<template #icon>
									<IconPaperclip :size="20" />
								</template>
								Datei aus Nextcloud anhängen
							</NcButton>
						</div>

						<div class="options">
							<NcCheckboxRadioSwitch v-model="form.silent" type="switch">
								Stumm senden (ohne Benachrichtigungston)
							</NcCheckboxRadioSwitch>
							<NcCheckboxRadioSwitch v-model="form.pin" type="switch">
								Nachricht anpinnen
							</NcCheckboxRadioSwitch>
							<NcCheckboxRadioSwitch v-if="!isPoll" v-model="form.disablePreview" type="switch">
								Keine Linkvorschau
							</NcCheckboxRadioSwitch>
							<NcCheckboxRadioSwitch v-model="form.protect" type="switch">
								Weiterleiten und Speichern verhindern
							</NcCheckboxRadioSwitch>
						</div>
						<p v-if="form.pin && channelOpt.unpinPrevious !== false" class="block__hint tp-muted">
							Beim Anpinnen wird der zuvor von der App angepinnte Post in diesem Kanal gelöst.
						</p>
					</section>

					<section class="block">
						<h3 class="block__title">
							Knöpfe und Fußzeile
						</h3>
						<p class="block__hint tp-muted">
							Knöpfe erscheinen unter dem Post und öffnen einen Link, z. B. zur Anmeldung oder zum Livestream.
						</p>
						<ButtonsEditor v-model="form.options.buttons" :max="8" />
						<div class="options">
							<NcCheckboxRadioSwitch v-if="hasFooter" v-model="form.options.footer" type="switch">
								Fußzeile des Kanals anhängen
							</NcCheckboxRadioSwitch>
							<NcCheckboxRadioSwitch v-if="!isPoll" :model-value="linkRefsOn" type="switch" @update:model-value="setLinkRefs">
								Bibelstellen verlinken
							</NcCheckboxRadioSwitch>
							<NcCheckboxRadioSwitch v-if="channelOpt.watermark && !isPoll" v-model="form.options.watermark" type="switch">
								Wasserzeichen auf Bilder setzen
							</NcCheckboxRadioSwitch>
							<NcCheckboxRadioSwitch v-if="channelOpt.feed && channelOpt.feed.enabled && !isPoll" v-model="form.options.noFeed" type="switch">
								Nicht auf der Website zeigen
							</NcCheckboxRadioSwitch>
						</div>
						<p v-if="hasFooter && form.options.footer" class="block__hint tp-muted">
							Fußzeile: {{ footerSummary }}{{ isPoll ? '. Unter einer Umfrage erscheinen nur ihre Knöpfe, nicht ihr Text.' : '' }}
						</p>
						<p v-if="linkRefsOn && !isPoll" class="block__hint tp-muted">
							Stellen wie „Joh 3,16“ werden zu Links auf {{ linkTargetLabel }}.
						</p>
						<p v-if="!hasFooter && channel && channel.isOwner" class="block__hint">
							<a class="block__link" :href="channelsUrl" @click.prevent="go('channels')">Fußzeile, Wasserzeichen und Linkziel für den Kanal einrichten</a>
						</p>
					</section>

					<section class="block">
						<h3 class="block__title">
							Bausteine
						</h3>
						<p class="block__hint tp-muted">
							Wechselnde Teile, die bei jedem Termin neu gewählt werden: ein Vers aus einer Versliste
							und ein Bild oder Text aus einer Zufallssammlung.
						</p>
						<div v-if="store.collections.length" class="parts">
							<div class="part">
								<NcSelect v-model="verseOption"
									:options="verseOptions"
									input-label="Vers"
									placeholder="Kein Vers"
									aria-label-combobox="Versliste wählen" />
								<label v-if="form.verseCollectionId" class="part__mode">
									<span>Welcher Vers?</span>
									<select v-model="form.verseMode">
										<option v-for="(label, id) in VERSE_MODES" :key="id" :value="id">
											{{ label }}
										</option>
									</select>
								</label>
							</div>
							<div v-if="!isPoll" class="part">
								<NcSelect v-model="poolOption"
									:options="poolOptions"
									input-label="Zufall"
									placeholder="Keine Zufallssammlung"
									aria-label-combobox="Zufallssammlung wählen" />
								<label v-if="form.poolCollectionId" class="part__mode">
									<span>Welcher Eintrag?</span>
									<select v-model="form.poolMode">
										<option v-for="(label, id) in POOL_MODES" :key="id" :value="id">
											{{ label }}
										</option>
									</select>
								</label>
							</div>
						</div>
						<p v-if="form.verseCollectionId || form.poolCollectionId" class="block__hint tp-muted">
							{{ placementHint }}
							<template v-if="poolHasMedia">
								Ein Bild oder Video aus der Zufallssammlung ersetzt die feste Datei.
							</template>
						</p>
						<p v-if="form.verseMode === 'memory'" class="block__hint tp-muted">
							Merkvers: Montag und Dienstag vollständig, Mittwoch und Donnerstag mit Lücken, ab Freitag nur der Anfang.
							Mit {vers_luecken} oder {vers_anfang} legst du die Form selbst fest.
						</p>
						<p v-if="verseIsPairs" class="block__hint tp-muted">
							Doppelvers: {vers} ist der Vers aus dem Tanach, {vers2} der passende Vers aus dem Neuen Testament.
							Ohne Platzhalter werden beide untereinander angehängt.
						</p>

						<div v-if="form.verseCollectionId && !isPoll" class="verse-image">
							<NcCheckboxRadioSwitch v-model="form.options.verseImage.enabled" type="switch" :disabled="!IMAGES_AVAILABLE">
								Versbild erzeugen: Vers auf ein Hintergrundbild setzen
							</NcCheckboxRadioSwitch>
							<p v-if="!IMAGES_AVAILABLE" class="block__hint tp-muted">
								Auf diesem Server fehlt die PHP-Erweiterung GD mit FreeType. Bitte die Administration fragen.
							</p>
							<div v-if="form.options.verseImage.enabled" class="verse-image__grid">
								<NcSelect v-model="backgroundOption"
									:options="backgroundOptions"
									input-label="Hintergründe"
									placeholder="Schlichter Farbverlauf"
									aria-label-combobox="Sammlung mit Hintergrundbildern wählen" />
								<label class="field">
									<span>Format</span>
									<select v-model="form.options.verseImage.format">
										<option v-for="(label, id) in IMAGE_FORMATS" :key="id" :value="id">
											{{ label }}
										</option>
									</select>
								</label>
								<label class="field">
									<span>Schrift</span>
									<select v-model="form.options.verseImage.font">
										<option value="serif">Mit Serifen (klassisch)</option>
										<option value="sans">Ohne Serifen (modern)</option>
									</select>
								</label>
								<label class="field field--inline">
									<span>Textfarbe</span>
									<input v-model="form.options.verseImage.color" type="color">
								</label>
								<label class="field">
									<span>Abdunkeln: {{ form.options.verseImage.shade }} %</span>
									<input v-model.number="form.options.verseImage.shade" type="range" min="0" max="85" step="5">
								</label>
								<NcCheckboxRadioSwitch v-model="form.options.verseImage.translation" type="switch">
									Übersetzung nennen
								</NcCheckboxRadioSwitch>
								<NcTextField v-model="form.options.verseImage.saveFolder"
									class="verse-image__folder"
									label="Gesendete Bilder auch speichern in (optional)"
									placeholder="z. B. Telegram-Planer/Versbilder" />
							</div>
							<div v-if="form.options.verseImage.enabled" class="verse-image__actions">
								<NcButton :disabled="verseImageLoading" @click="loadVerseImage">
									<template #icon>
										<NcLoadingIcon v-if="verseImageLoading" :size="20" />
										<IconImage v-else :size="20" />
									</template>
									{{ verseImageUrl ? 'Vorschau erneuern' : 'Vorschau erzeugen' }}
								</NcButton>
								<NcButton variant="tertiary" :disabled="verseImageLoading" @click="saveVerseImage">
									<template #icon>
										<IconContentSave :size="20" />
									</template>
									In meinen Dateien speichern
								</NcButton>
								<span class="tp-muted">Für Telegram und andere Kanäle; der Verstext steht dann auf dem Bild.</span>
							</div>
						</div>

						<p class="block__hint">
							<a class="block__link" :href="collectionsUrl" @click.prevent="go('collections')">
								{{ store.collections.length ? 'Sammlungen verwalten' : 'Erste Sammlung anlegen, z. B. „Vers des Tages“' }}
							</a>
						</p>
						<NcNoteCard v-for="note in blockNotes" :key="note" type="warning">
							{{ note }}
						</NcNoteCard>
					</section>

					<section class="block">
						<h3 class="block__title">
							Einordnung
						</h3>
						<div class="parts">
							<div class="part">
								<label class="field">
									<span>Reihe</span>
									<select v-model="seriesSelect">
										<option :value="null">Keine Reihe</option>
										<option v-for="s in channelSeries" :key="s.id" :value="s.id">
											{{ s.name }} ({{ s.posts }} {{ s.posts === 1 ? 'Teil' : 'Teile' }})
										</option>
										<option value="new">Neue Reihe anlegen …</option>
									</select>
								</label>
								<p v-if="form.seriesId" class="block__hint tp-muted">
									Die Teile werden nach ihrem ersten Termin nummeriert. {teil} ergibt „Teil 3 von 8“,
									{vorheriger_teil} den Link auf den vorherigen Teil im Kanal{{ currentSeries && currentSeries.linkPrevious ? '; ohne Platzhalter wird der Link unten angehängt' : '' }}.
								</p>
							</div>
							<div class="part">
								<TopicsInput v-model="form.options.topics" :options="topicSuggestions" />
								<p class="block__hint tp-muted">
									{{ channelOpt.index && channelOpt.index.enabled
										? 'Der Post erscheint nach dem Senden im angepinnten Themenverzeichnis des Kanals.'
										: 'Themen helfen beim Suchen. Im Kanal lässt sich zusätzlich ein Themenverzeichnis einschalten.' }}
								</p>
							</div>
						</div>
					</section>

					<section class="block">
						<h3 class="block__title">
							Zeitplan
						</h3>
						<ScheduleEditor v-model="form.schedule"
							:post-id="post ? post.id : null"
							:location="schedulePreview?.location || null"
							:sun="schedulePreview?.sun || null" />
						<p v-if="bestHint" class="besthint">
							<IconChart :size="18" />
							<span>
								In diesem Kanal kamen bisher die meisten Reaktionen
								<strong>{{ bestHint.best.map(b => b.label).join(' und ') }}</strong>{{ bestHint.provisional ? ' (vorläufig, noch wenige Daten)' : '' }}.
							</span>
						</p>
					</section>

					<section class="block">
						<h3 class="block__title">
							Nach dem Senden
						</h3>
						<div class="parts">
							<label class="field">
								<span>Im Kanal löschen</span>
								<select v-model.number="form.options.deleteAfter">
									<option v-for="o in deleteOptions" :key="o.value" :value="o.value">
										{{ o.label }}
									</option>
								</select>
							</label>
							<label v-if="!isPoll" class="field">
								<span>Bewährten Post wiederholen</span>
								<select v-model.number="form.options.repostDays">
									<option v-for="o in repostOptions" :key="o.value" :value="o.value">
										{{ o.label }}
									</option>
								</select>
							</label>
						</div>
						<p v-if="form.options.deleteAfter" class="block__hint tp-muted">
							Für kurzlebige Hinweise wie „Livestream startet gleich“. Telegram erlaubt Bots das Löschen nur innerhalb von 48 Stunden.
						</p>
						<p v-if="form.options.repostDays" class="block__hint tp-muted">
							Nach dem Senden plant die App eine Wiederholung mit Hinweis auf den ursprünglichen Post. Du kannst sie vorher noch anpassen oder löschen.
						</p>
						<div v-if="hasCountdown && !isPoll" class="live">
							<NcCheckboxRadioSwitch v-model="form.options.live.enabled" type="switch">
								Countdown im gesendeten Post laufend aktualisieren
							</NcCheckboxRadioSwitch>
							<template v-if="form.options.live.enabled">
								<label class="field field--inline">
									<span>Aktualisieren alle</span>
									<select v-model.number="form.options.live.interval">
										<option v-for="o in liveIntervals" :key="o.value" :value="o.value">
											{{ o.label }}
										</option>
									</select>
								</label>
								<NcTextArea v-model="form.options.live.finalText"
									label="Text, wenn der Zeitpunkt erreicht ist (optional)"
									placeholder="z. B. Schabbat Schalom!"
									resize="vertical"
									:rows="2" />
								<p class="block__hint tp-muted">
									Ohne eigenen Text wird der Countdown am Ende durch „jetzt“ ersetzt. Bearbeitet wird höchstens 47 Stunden lang.
								</p>
							</template>
						</div>
					</section>

					<section class="block block--switch">
						<NcCheckboxRadioSwitch v-model="form.enabled" type="switch">
							Post ist aktiv und wird automatisch gesendet
						</NcCheckboxRadioSwitch>
					</section>

					<CommentsPanel v-if="post" :key="'c' + post.id" :post-id="post.id" />
				</div>

				<aside class="editor__side">
					<div class="side">
						<TelegramPreview :html="textPreview.html"
							:media="previewMedia"
							:buttons="textPreview.buttons"
							:poll="isPoll ? textPreview.poll || pollFallback : null"
							:channel-name="channelOption ? channelOption.label : ''"
							:channel-id="channelOption ? channelOption.id : null"
							:time-label="previewTime"
							:silent="form.silent"
							:pin="form.pin"
							:protect="form.protect"
							:delete-after="deleteLabel" />

						<div class="dates">
							<p v-if="scheduleError" class="dates__error">
								<IconAlert :size="18" /> {{ scheduleError }}
							</p>
							<template v-else-if="schedulePreview">
								<p class="dates__summary">
									{{ schedulePreview.summary }}
								</p>
								<ol v-if="schedulePreview.occurrences.length" class="dates__list">
									<li v-for="(ts, i) in schedulePreview.occurrences" :key="ts" :class="{ 'dates__first': i === 0 }">
										<span class="tp-tabular">{{ fmtDateTimeShort(ts, form.schedule.timezone) }}</span>
										<span v-if="i === 0" class="tp-muted">{{ fmtRelative(ts) }}</span>
									</li>
								</ol>
								<p v-else-if="form.schedule.type !== 'follow' && form.schedule.type !== 'sighting'" class="dates__error">
									Für diesen Zeitplan gibt es keinen Termin in der Zukunft.
								</p>
							</template>
							<p v-if="form.content.includes('{') || form.verseCollectionId || form.poolCollectionId" class="tp-muted dates__note">
								Platzhalter und Bausteine sind für den nächsten Termin ausgefüllt.
								<template v-if="randomPreview">
									Was zufällig gewählt wird, ist nur ein Beispiel.
								</template>
							</p>
						</div>

						<div class="check">
							<NcButton :disabled="checking" wide @click="runCheck(true)">
								<template #icon>
									<NcLoadingIcon v-if="checking" :size="20" />
									<IconCheckList v-else :size="20" />
								</template>
								Vor dem Senden prüfen
							</NcButton>
							<template v-if="checkResult">
								<p v-if="!checkResult.issues.length" class="check__ok">
									<IconCheckCircle :size="18" /> Keine Probleme gefunden.
								</p>
								<ul v-else class="check__list">
									<li v-for="(issue, i) in checkResult.issues" :key="i" class="check__item" :class="'check__item--' + issue.level">
										<component :is="issueIcon(issue.level)" :size="18" class="check__icon" />
										<span>{{ issue.message }}</span>
									</li>
								</ul>
								<p class="tp-muted check__note">
									Geprüft {{ fmtRelative(checkResult.checkedAt) }}: Kanal, Platzhalter, Länge, Datei, Links und häufige Tippfehler.
								</p>
							</template>
						</div>
					</div>
				</aside>
			</div>

			<NcDialog v-model:open="rejectOpen"
				name="Post ablehnen"
				size="small"
				:buttons="rejectButtons"
				is-form
				@submit="reject">
				<NcTextArea v-model="rejectNote"
					label="Was soll geändert werden?"
					resize="vertical"
					:rows="4" />
			</NcDialog>

			<NcDialog v-model:open="conflictOpen"
				name="Inzwischen geändert"
				size="small"
				:buttons="conflictButtons">
				<p class="conflict__text">
					{{ conflictMessage }}
				</p>
				<p class="tp-muted">
					„Neu laden“ zeigt die gespeicherte Fassung; deine Änderungen gehen dabei verloren.
					„Meine Fassung speichern“ überschreibt die andere Fassung. Sie bleibt unter „Frühere Fassungen“ erhalten.
				</p>
			</NcDialog>

			<NcDialog v-model:open="templateOpen"
				name="Als Vorlage speichern"
				size="small"
				:buttons="templateButtons"
				is-form
				@submit="saveAsTemplate">
				<div class="tpl">
					<NcTextField v-model="templateName" label="Name der Vorlage" placeholder="z. B. Gemeindeabend" />
					<p class="tp-muted">
						Schreibe in Titel oder Text Felder wie <code>[[Thema]]</code>, <code>[[Referent]]</code> oder <code>[[Datum]]</code>.
						Beim Anlegen eines Posts aus der Vorlage werden nur diese Felder abgefragt.
					</p>
					<p v-if="templateFields.length" class="tpl__fields">
						Felder: <span v-for="f in templateFields" :key="f" class="tpl__field">{{ f }}</span>
					</p>
				</div>
			</NcDialog>

			<VersionsDialog v-model:open="versionsOpen" :post-id="post ? post.id : null" @restore="restoreVersion" />
		</form>
	</div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { getFilePickerBuilder, showError, showSuccess, showWarning } from '@nextcloud/dialogs'
import { generateUrl } from '@nextcloud/router'
import IconAlert from 'vue-material-design-icons/AlertCircle.vue'
import IconChart from 'vue-material-design-icons/ChartLine.vue'
import IconAlertOutline from 'vue-material-design-icons/AlertOutline.vue'
import IconBack from 'vue-material-design-icons/ArrowLeft.vue'
import IconCheck from 'vue-material-design-icons/Check.vue'
import IconCheckCircle from 'vue-material-design-icons/CheckCircleOutline.vue'
import IconCheckList from 'vue-material-design-icons/FormatListChecks.vue'
import IconClose from 'vue-material-design-icons/Close.vue'
import IconContentSave from 'vue-material-design-icons/ContentSave.vue'
import IconCopy from 'vue-material-design-icons/ContentCopy.vue'
import IconDelete from 'vue-material-design-icons/Delete.vue'
import IconFile from 'vue-material-design-icons/FileOutline.vue'
import IconHistory from 'vue-material-design-icons/History.vue'
import IconImage from 'vue-material-design-icons/ImageOutline.vue'
import IconInfo from 'vue-material-design-icons/InformationOutline.vue'
import IconMessage from 'vue-material-design-icons/MessageTextOutline.vue'
import IconPaperclip from 'vue-material-design-icons/Paperclip.vue'
import IconPoll from 'vue-material-design-icons/Poll.vue'
import IconSend from 'vue-material-design-icons/Send.vue'
import IconTemplate from 'vue-material-design-icons/FileDocumentEdit.vue'

import ButtonsEditor from '../components/ButtonsEditor.vue'
import CommentsPanel from '../components/CommentsPanel.vue'
import MessageEditor from '../components/MessageEditor.vue'
import PollEditor from '../components/PollEditor.vue'
import ScheduleEditor from '../components/ScheduleEditor.vue'
import StateChip from '../components/StateChip.vue'
import TelegramPreview from '../components/TelegramPreview.vue'
import TopicsInput from '../components/TopicsInput.vue'
import VersionsDialog from '../components/VersionsDialog.vue'
import { api, errorMessage } from '../api.js'
import {
	canApproveIn, channelById, currentUserId, go, IMAGE_FORMATS, IMAGES_AVAILABLE, knownTopics, MAX_DELETE_MINUTES,
	POOL_MODES, reloadCollections, reloadSeries, removePost, store, timezone, TRANSLATIONS, upsertPost, VERSE_MODES,
} from '../store.js'
import { debounce, fmtDateTimeShort, fmtRelative, fmtTime, formatBytes, todayIso } from '../utils.js'

const props = defineProps({
	postId: { type: [Number, String], required: true },
})

const mediaTypes = [
	{ id: 'auto', label: 'Automatisch erkennen' },
	{ id: 'photo', label: 'Foto' },
	{ id: 'video', label: 'Video' },
	{ id: 'audio', label: 'Audio' },
	{ id: 'animation', label: 'Animation (GIF)' },
	{ id: 'document', label: 'Datei (unverändert)' },
]

const kinds = [
	{ id: 'message', label: 'Nachricht', icon: IconMessage },
	{ id: 'poll', label: 'Umfrage', icon: IconPoll },
]

const deleteOptions = [
	{ value: 0, label: 'Nicht löschen' },
	{ value: 15, label: 'nach 15 Minuten' },
	{ value: 30, label: 'nach 30 Minuten' },
	{ value: 60, label: 'nach 1 Stunde' },
	{ value: 120, label: 'nach 2 Stunden' },
	{ value: 180, label: 'nach 3 Stunden' },
	{ value: 360, label: 'nach 6 Stunden' },
	{ value: 720, label: 'nach 12 Stunden' },
	{ value: 1440, label: 'nach 1 Tag' },
	{ value: MAX_DELETE_MINUTES, label: 'nach knapp 2 Tagen (47 Std.)' },
]

const repostOptions = [
	{ value: 0, label: 'Nicht wiederholen' },
	{ value: 30, label: 'nach 1 Monat' },
	{ value: 90, label: 'nach 3 Monaten' },
	{ value: 180, label: 'nach 6 Monaten' },
	{ value: 365, label: 'nach 1 Jahr' },
	{ value: 730, label: 'nach 2 Jahren' },
]

const liveIntervals = [
	{ value: 5, label: '5 Minuten' },
	{ value: 15, label: '15 Minuten' },
	{ value: 30, label: '30 Minuten' },
	{ value: 60, label: 'Stunde' },
	{ value: 180, label: '3 Stunden' },
]

function defaultSchedule() {
	const tz = timezone()
	const now = new Date()
	const hour = String((now.getHours() + 1) % 24).padStart(2, '0')
	return {
		type: 'once',
		timezone: tz,
		timeMode: 'fixed',
		time: `${hour}:00`,
		offset: 0,
		date: todayIso(tz),
		interval: 1,
		weekdays: [5],
		dayMode: 'day',
		monthDay: 1,
		nth: 1,
		nthWeekday: 1,
		month: new Date().getMonth() + 1,
		moonPhase: 'new',
		moonOffset: 0,
		dayOffset: 0,
		crescentLevel: 'B',
		afterPostId: null,
		delayMinutes: 120,
		start: todayIso(tz),
		end: null,
		maxRuns: null,
		months: [],
	}
}

function defaultOptions() {
	return {
		kind: 'message',
		poll: { options: ['', ''], multiple: false, quiz: false, correct: 0, explanation: '', closeHours: 0, save: true },
		buttons: [],
		footer: true,
		linkRefs: null,
		watermark: true,
		deleteAfter: 0,
		live: { enabled: false, interval: 60, finalText: '' },
		verseImage: { enabled: false, format: 'square', font: 'serif', color: '#ffffff', shade: 45, backgroundCollectionId: null, translation: true, saveFolder: '' },
		topics: [],
		repostDays: 0,
	}
}

function optionsFrom(o) {
	const d = defaultOptions()
	o = o || {}
	return {
		kind: o.kind === 'poll' ? 'poll' : 'message',
		poll: o.poll ? { ...d.poll, ...o.poll, options: [...(o.poll.options || d.poll.options)], correct: o.poll.correct ?? 0, explanation: o.poll.explanation || '' } : d.poll,
		buttons: Array.isArray(o.buttons) ? o.buttons.map(b => ({ text: b.text || '', url: b.url || '', newRow: !!b.newRow })) : [],
		footer: o.footer !== false,
		linkRefs: typeof o.linkRefs === 'boolean' ? o.linkRefs : null,
		watermark: o.watermark !== false,
		deleteAfter: Number(o.deleteAfter) || 0,
		live: o.live ? { ...d.live, ...o.live, finalText: o.live.finalText || '' } : d.live,
		verseImage: o.verseImage ? { ...d.verseImage, ...o.verseImage, backgroundCollectionId: o.verseImage.backgroundCollectionId ?? null, saveFolder: o.verseImage.saveFolder || '' } : d.verseImage,
		topics: Array.isArray(o.topics) ? [...o.topics] : [],
		repostDays: Number(o.repostDays) || 0,
		noFeed: !!o.noFeed,
		omerStart: o.omerStart || '',
	}
}

function emptyForm() {
	const defaultChannel = store.channels.find(c => c.id === store.settings?.defaultChannelId) || store.channels[0]
	return {
		title: '',
		channelId: defaultChannel?.id ?? null,
		content: '',
		parseMode: 'HTML',
		mediaPath: null,
		mediaFileId: null,
		mediaType: 'auto',
		silent: false,
		protect: false,
		disablePreview: false,
		pin: false,
		enabled: true,
		verseCollectionId: null,
		verseMode: 'day',
		poolCollectionId: null,
		poolMode: 'shuffle',
		options: defaultOptions(),
		seriesId: null,
		schedule: defaultSchedule(),
	}
}

/** Formular aus Post-Daten (gespeicherter Post, Fassung, Vorlage). */
function formFrom(p) {
	const base = emptyForm()
	const known = p.channelId && channelById(p.channelId) ? p.channelId : base.channelId
	return {
		title: p.title ?? '',
		channelId: known,
		content: p.content ?? '',
		parseMode: p.parseMode === 'plain' ? 'plain' : 'HTML',
		mediaPath: p.mediaPath ?? null,
		mediaFileId: p.mediaFileId ?? null,
		mediaType: p.mediaType || 'auto',
		silent: !!p.silent,
		protect: !!p.protect,
		disablePreview: !!p.disablePreview,
		pin: !!p.pin,
		enabled: p.enabled ?? true,
		verseCollectionId: p.verseCollectionId ?? null,
		verseMode: p.verseMode || 'day',
		poolCollectionId: p.poolCollectionId ?? null,
		poolMode: p.poolMode || 'shuffle',
		options: optionsFrom(p.options),
		seriesId: p.seriesId ?? null,
		schedule: { ...defaultSchedule(), ...(p.schedule || {}), end: p.schedule?.end ?? null, maxRuns: p.schedule?.maxRuns ?? null, months: p.schedule?.months ?? [] },
	}
}

const loading = ref(false)
const notFound = ref(false)
const saving = ref(false)
const sending = ref(false)
const post = ref(null)
const form = reactive(emptyForm())
const snapshot = ref('')
const mediaInfo = reactive({ mime: '', size: 0 })

const textPreview = reactive({ html: '', length: 0, occurrence: null, blocks: null, buttons: [], poll: null, verseImage: false })
const schedulePreview = ref(null)
const scheduleError = ref('')

const isNew = computed(() => props.postId === 'new')
const isPoll = computed(() => form.options.kind === 'poll')
const thumbFailed = ref(false)
const reviewing = ref(false)
const rejectOpen = ref(false)
const rejectNote = ref('')
const versionsOpen = ref(false)
const approvalInfo = ref(null)

const channel = computed(() => channelById(form.channelId))
const channelOpt = computed(() => channel.value?.options || {})
const approvalChannel = computed(() => !!channel.value?.requireApproval)
const canApproveHere = computed(() => canApproveIn(channel.value))
const perms = computed(() => {
	if (post.value?.permissions && post.value.channelId === form.channelId) {
		return post.value.permissions
	}
	const role = channel.value?.role
	const moderator = role === 'owner' || role === 'moderator'
	return {
		edit: !!role,
		delete: moderator || (!!role && (!post.value || post.value.authorId === currentUserId)),
		send: approvalChannel.value ? moderator : !!role,
		approve: moderator && approvalChannel.value,
	}
})

const channelProblem = computed(() => {
	const h = channel.value?.health
	return h && h.ok === false && h.problems?.length ? h.problems.join(' ') : ''
})

const agentHeading = computed(() => {
	const name = post.value?.options?.agent?.name || ''
	if (post.value?.state === 'submitted') {
		return `Zur Prüfung eingereicht von Agent „${name}“`
	}
	if (post.value?.state === 'draft') {
		return `Entwurf von Agent „${name}“`
	}
	return `Von Agent „${name}“`
})

const isAgentDraft = computed(() => post.value?.state === 'draft' || post.value?.state === 'submitted')

/**
 * Entwurf eines Agenten nach Prüfung aktivieren; wer im Kanal freigeben darf, gibt ihn dabei gleich frei.
 */
async function activateDraft() {
	if (dirty.value) {
		form.enabled = true
		await save()
		if (dirty.value || !post.value?.enabled) {
			return
		}
	} else {
		reviewing.value = true
		try {
			const saved = await api.setEnabled(post.value.id, true)
			upsertPost(saved)
			applyPost(saved)
		} catch (e) {
			showError(errorMessage(e))
			reviewing.value = false
			return
		}
		reviewing.value = false
	}
	if (approvalChannel.value && post.value?.approval === 'pending' && perms.value.approve) {
		await approve()
	} else {
		showSuccess('Aktiviert')
	}
}

const byline = computed(() => {
	if (!post.value) {
		return ''
	}
	const parts = [`Angelegt von ${post.value.authorName}`]
	if (post.value.updatedBy && post.value.updatedBy !== post.value.authorId) {
		parts.push(`zuletzt geändert von ${post.value.updatedByName}`)
	}
	if (approvalChannel.value && post.value.approval === 'approved' && post.value.approvedByName) {
		parts.push(`freigegeben von ${post.value.approvedByName}`)
	}
	return parts.join(', ')
})

const pendingHeading = computed(() => {
	const n = post.value?.approvalStages || 1
	if (n <= 1) {
		return 'Wartet auf Freigabe'
	}
	return `Wartet auf Freigabe – Stufe ${(post.value.approvalStage || 0) + 1} von ${n}: ${post.value.approvalStageName}`
})

function stageLine(stage, i) {
	const info = approvalInfo.value
	const done = (info?.history || []).filter(h => h.stage === i).pop()
	if (i < info.current && done) {
		return ` – freigegeben von ${done.name}, ${fmtDateTimeShort(done.at, timezone())}`
	}
	const names = stage.members.slice(0, 4).join(', ') + (stage.members.length > 4 ? ' …' : '')
	return names ? ` – ${names}` : ''
}

const mediaLine = computed(() => {
	let line = form.mediaPath || ''
	if (mediaInfo.size) {
		line += ` (${formatBytes(mediaInfo.size)})`
	}
	const owner = post.value?.mediaOwner
	if (owner && owner !== currentUserId && post.value?.mediaFileId === form.mediaFileId) {
		line += `, aus den Dateien von ${owner === post.value.authorId ? post.value.authorName : owner}`
	}
	return line
})

const rejectButtons = computed(() => [
	{ label: 'Abbrechen', callback: () => { rejectOpen.value = false } },
	{ label: 'Ablehnen', type: 'submit', variant: 'error', disabled: rejectNote.value.trim() === '' || reviewing.value },
])

async function loadApprovals() {
	if (!post.value || !approvalChannel.value) {
		approvalInfo.value = null
		return
	}
	try {
		approvalInfo.value = await api.approvals(post.value.id)
	} catch {
		approvalInfo.value = null
	}
}

async function approve() {
	reviewing.value = true
	const before = post.value.approvalStageName
	try {
		const saved = await api.approve(post.value.id)
		upsertPost(saved)
		applyPost(saved)
		if (saved.approval === 'pending') {
			showSuccess(`„${before}“ freigegeben. Jetzt ist „${saved.approvalStageName}“ an der Reihe.`)
		} else {
			showSuccess('Freigegeben')
		}
		loadApprovals()
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		reviewing.value = false
	}
}

async function reject() {
	reviewing.value = true
	try {
		const saved = await api.reject(post.value.id, rejectNote.value.trim())
		upsertPost(saved)
		applyPost(saved)
		rejectOpen.value = false
		rejectNote.value = ''
		showSuccess('Abgelehnt. Die Person wurde benachrichtigt.')
		loadApprovals()
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		reviewing.value = false
	}
}
const dirty = computed(() => snapshot.value !== '' && JSON.stringify(form) !== snapshot.value)
watch(dirty, (v) => { store.dirty = v })

const channelOptions = computed(() => store.channels.map(c => ({ id: c.id, label: c.name })))
const channelOption = computed({
	get: () => channelOptions.value.find(o => o.id === form.channelId) || null,
	set: (o) => { form.channelId = o ? o.id : null },
})
const channelsUrl = generateUrl('/apps/telegramplaner/view/channels')

// ---- Knöpfe, Fußzeile, Bibelstellen -------------------------------------------

const hasFooter = computed(() => !!(channelOpt.value.footer || channelOpt.value.footerButtons?.length))
const footerSummary = computed(() => {
	const parts = []
	if (channelOpt.value.footer) {
		const first = channelOpt.value.footer.replace(/<[^>]+>/g, '').split('\n').find(l => l.trim() !== '') || ''
		parts.push(`„${first.length > 60 ? first.slice(0, 60) + ' …' : first}“`)
	}
	const n = channelOpt.value.footerButtons?.length || 0
	if (n) {
		parts.push(n === 1 ? 'ein Knopf' : `${n} Knöpfe`)
	}
	return parts.join(' und ')
})
const linkRefsOn = computed(() => form.options.linkRefs ?? !!channelOpt.value.linkRefs)
function setLinkRefs(value) {
	form.options.linkRefs = value === !!channelOpt.value.linkRefs ? null : value
}
const linkTargetLabel = computed(() => {
	const target = channelOpt.value.linkTarget || 'bibleserver:SLT'
	if (target.startsWith('bibleserver:')) {
		const code = target.slice(12)
		return `bibleserver.com (${TRANSLATIONS[code] || code})`
	}
	return target.replace(/^https?:\/\//, '').split('/')[0]
})

// ---- Bausteine ---------------------------------------------------------------

const collectionsUrl = generateUrl('/apps/telegramplaner/view/collections')

function collectionLabel(c) {
	const owner = c.ownerId !== currentUserId ? `, von ${c.ownerName}` : ''
	if (c.kind === 'verses') {
		return `${c.name} (${c.count} ${c.pairs ? 'Paare' : 'Verse'}${owner})`
	}
	return `${c.name} (${c.source === 'folder' ? 'Ordner, ' : ''}${c.count} Einträge${owner})`
}

const verseOptions = computed(() => store.collections.filter(c => c.kind === 'verses').map(c => ({ id: c.id, label: collectionLabel(c) })))
const poolOptions = computed(() => store.collections.filter(c => c.kind === 'pool').map(c => ({ id: c.id, label: collectionLabel(c) })))
const backgroundOptions = computed(() => store.collections.filter(c => c.kind === 'pool' && c.source === 'folder').map(c => ({ id: c.id, label: collectionLabel(c) })))
const verseOption = computed({
	get: () => verseOptions.value.find(o => o.id === form.verseCollectionId) || null,
	set: (o) => { form.verseCollectionId = o ? o.id : null },
})
const poolOption = computed({
	get: () => poolOptions.value.find(o => o.id === form.poolCollectionId) || null,
	set: (o) => { form.poolCollectionId = o ? o.id : null },
})
const backgroundOption = computed({
	get: () => backgroundOptions.value.find(o => o.id === form.options.verseImage.backgroundCollectionId) || null,
	set: (o) => { form.options.verseImage.backgroundCollectionId = o ? o.id : null },
})
const verseIsPairs = computed(() => !!store.collections.find(c => c.id === form.verseCollectionId)?.pairs)
const poolFile = computed(() => textPreview.blocks?.pool?.fileId ? textPreview.blocks.pool : null)
const poolHasMedia = computed(() => {
	const c = store.collections.find(x => x.id === form.poolCollectionId)
	return !!c && c.source === 'folder'
})
const blockNotes = computed(() => textPreview.blocks?.notes || [])
const randomPreview = computed(() => !!(textPreview.blocks?.verse?.random || textPreview.blocks?.pool?.random))
const placementHint = computed(() => {
	const verse = !!form.verseCollectionId
	const pool = !!form.poolCollectionId && !isPoll.value
	const hasVerse = /\{vers2?(_text|_stelle|_uebersetzung|_luecken|_anfang)?\}/.test(form.content)
	const hasPool = form.content.includes('{zufall}')
	if ((!verse || hasVerse) && (!pool || hasPool)) {
		return 'Die Bausteine stehen dort, wo im Text die Platzhalter stehen.'
	}
	if (verse && pool && !hasVerse && !hasPool) {
		return 'Zufallstext und Vers werden unter deinem Text angehängt. Mit {zufall} und {vers} im Text bestimmst du die Stelle selbst.'
	}
	return verse && !hasVerse
		? 'Der Vers wird unter deinem Text angehängt. Mit {vers} im Text bestimmst du die Stelle selbst.'
		: 'Der Zufallstext wird unter deinem Text angehängt. Mit {zufall} im Text bestimmst du die Stelle selbst.'
})

// ---- Versbild -------------------------------------------------------------------

const verseImageUrl = ref('')
const verseImageLoading = ref(false)

async function loadVerseImage() {
	verseImageLoading.value = true
	try {
		const result = await api.verseImage(draftPayload())
		verseImageUrl.value = result.image
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		verseImageLoading.value = false
	}
}

async function saveVerseImage() {
	verseImageLoading.value = true
	try {
		const result = await api.verseImage({ ...draftPayload(), save: true })
		showSuccess(`Gespeichert unter ${result.path}`)
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		verseImageLoading.value = false
	}
}

const verseImageOn = computed(() => !isPoll.value && form.options.verseImage.enabled && !!form.verseCollectionId)
const refreshVerseImage = debounce(() => {
	if (verseImageOn.value && IMAGES_AVAILABLE) {
		loadVerseImage()
	}
}, 900)
watch(() => [verseImageOn.value, form.verseCollectionId, form.verseMode, JSON.stringify(form.options.verseImage), form.channelId, form.options.watermark], () => {
	if (!verseImageOn.value) {
		verseImageUrl.value = ''
		return
	}
	refreshVerseImage()
})

// ---- Reihen und Themen ------------------------------------------------------------

const channelSeries = computed(() => store.series.filter(s => s.channelId === form.channelId))
const currentSeries = computed(() => store.series.find(s => s.id === form.seriesId) || null)
const seriesSelect = computed({
	get: () => form.seriesId,
	set: (v) => {
		if (v === 'new') {
			createSeries()
			return
		}
		form.seriesId = v
	},
})

async function createSeries() {
	const name = window.prompt('Name der neuen Reihe, z. B. „Das Buch Ruth“')
	if (!name || !name.trim()) {
		return
	}
	try {
		const series = await api.createSeries({ name: name.trim(), channelId: form.channelId, linkPrevious: true })
		await reloadSeries()
		form.seriesId = series.id
		showSuccess(`Reihe „${series.name}“ angelegt`)
	} catch (e) {
		showError(errorMessage(e))
	}
}

const topicSuggestions = computed(() => knownTopics())

// ---- Nach dem Senden ---------------------------------------------------------------

const hasCountdown = computed(() => form.content.includes('{countdown'))
const deleteLabel = computed(() => {
	const m = form.options.deleteAfter
	if (!m) {
		return ''
	}
	return m < 60 ? `${m} Min.` : (m < 1440 ? `${Math.round(m / 60)} Std.` : `${Math.round(m / 1440 * 10) / 10} Tagen`)
})

// ---- Vorschau-Daten ------------------------------------------------------------------

const mediaName = computed(() => (form.mediaPath || '').split('/').pop())
const mediaIsImage = computed(() => mediaInfo.mime ? mediaInfo.mime.startsWith('image/') : /\.(jpe?g|png|webp|gif)$/i.test(form.mediaPath || ''))
const thumbUrl = computed(() => generateUrl(`/core/preview?fileId=${form.mediaFileId}&x=96&y=96&a=0`))
const previewMedia = computed(() => {
	if (isPoll.value) {
		return null
	}
	if (verseImageOn.value) {
		const ref = textPreview.blocks?.verse?.reference || ''
		return { kind: 'verseImage', name: `Versbild ${ref}`.trim(), url: verseImageUrl.value || null, mime: 'image/jpeg' }
	}
	if (poolFile.value) {
		return { name: poolFile.value.fileName, fileId: poolFile.value.fileId, mime: poolFile.value.mime || '' }
	}
	return form.mediaPath
		? { name: mediaName.value, fileId: form.mediaFileId, mime: mediaInfo.mime || (mediaIsImage.value ? 'image/jpeg' : '') }
		: null
})
const pollFallback = computed(() => ({
	question: '',
	options: form.options.poll.options,
	quiz: form.options.poll.quiz,
	correct: form.options.poll.correct,
	multiple: form.options.poll.multiple,
}))
const previewTime = computed(() => {
	const ts = schedulePreview.value?.occurrences?.[0]
	return ts ? fmtTime(ts, form.schedule.timezone) : ''
})

// ---- Laden und Speichern -----------------------------------------------------------

function applyPost(p) {
	post.value = p
	Object.assign(form, formFrom(p))
	snapshot.value = JSON.stringify(form)
	staleBy.value = ''
}

async function load() {
	if (isNew.value) {
		snapshot.value = JSON.stringify(form)
		applyPrefill()
		return
	}
	loading.value = true
	try {
		applyPost(await api.post(props.postId))
		loadApprovals()
	} catch (e) {
		if (e?.response?.status === 404) {
			notFound.value = true
		} else {
			showError(errorMessage(e))
		}
	} finally {
		loading.value = false
	}
}

async function reload() {
	try {
		applyPost(await api.post(post.value.id))
		upsertPost(post.value)
		loadApprovals()
		refreshText()
		refreshSchedule()
	} catch (e) {
		showError(errorMessage(e))
	}
}

/** Vorbelegung aus Vorlage, Verlauf oder dem Dateien-Menü „Als Telegram-Post planen“. */
function applyPrefill() {
	if (store.prefill) {
		const data = store.prefill
		store.prefill = null
		Object.assign(form, formFrom({ ...data, enabled: data.enabled ?? true }))
		return
	}
	const params = new URLSearchParams(window.location.search)
	const file = params.get('file')
	if (file) {
		const name = file.split('/').pop()
		form.mediaPath = file
		form.mediaFileId = params.get('fileId') ? Number(params.get('fileId')) : null
		form.title = name.replace(/\.[^.]+$/, '')
		mediaInfo.mime = /\.(jpe?g|png|webp|gif)$/i.test(name) ? 'image/' + name.split('.').pop().toLowerCase().replace('jpg', 'jpeg') : ''
		window.history.replaceState({}, '', window.location.pathname)
	}
}

function payload() {
	return JSON.parse(JSON.stringify(form))
}

function draftPayload() {
	return { ...payload(), postId: post.value?.id ?? null, runCount: post.value?.runCount || 0 }
}

const conflictOpen = ref(false)
const conflictMessage = ref('')
const conflictButtons = computed(() => [
	{ label: 'Abbrechen', callback: () => { conflictOpen.value = false } },
	{ label: 'Neu laden', callback: () => { conflictOpen.value = false; reload() } },
	{ label: 'Meine Fassung speichern', variant: 'primary', callback: () => { conflictOpen.value = false; save(true) } },
])

async function save(force = false) {
	saving.value = true
	try {
		const data = payload()
		if (!isNew.value) {
			data.baseUpdatedAt = post.value.updatedAt
			if (force === true) {
				data.force = true
			}
		}
		const saved = isNew.value ? await api.createPost(data) : await api.updatePost(post.value.id, data)
		upsertPost(saved)
		applyPost(saved)
		store.dirty = false
		if (saved.approval === 'pending' && channelById(saved.channelId)?.requireApproval) {
			showSuccess('Gespeichert und zur Freigabe vorgelegt')
		} else {
			showSuccess(saved.enabled && saved.nextRun
				? `Gespeichert. Nächster Termin: ${fmtDateTimeShort(saved.nextRun, saved.schedule.timezone)}`
				: 'Gespeichert')
		}
		if (isNew.value) {
			go('edit', saved.id, { replace: true })
		} else {
			loadApprovals()
		}
		return saved
	} catch (e) {
		if (e?.response?.status === 409) {
			conflictMessage.value = errorMessage(e)
			conflictOpen.value = true
		} else {
			showError(errorMessage(e))
		}
		return null
	} finally {
		saving.value = false
	}
}

async function sendNow() {
	if (dirty.value) {
		if (!window.confirm('Die Änderungen werden zuerst gespeichert. Fortfahren?')) {
			return
		}
		if (!(await save())) {
			return
		}
	}
	const result = await runCheck(true)
	const errors = (result?.issues || []).filter(i => i.level === 'error')
	const warnings = (result?.issues || []).filter(i => i.level === 'warning')
	const name = channelOption.value?.label || 'den Kanal'
	let question = `Jetzt sofort an ${name} senden? Der Zeitplan bleibt unverändert.`
	if (errors.length) {
		question = `Die Prüfung meldet ${errors.length === 1 ? 'einen Fehler' : errors.length + ' Fehler'}:\n\n• ${errors.map(i => i.message).join('\n• ')}\n\nTrotzdem jetzt an ${name} senden?`
	} else if (warnings.length) {
		question = `Die Prüfung meldet ${warnings.length === 1 ? 'einen Hinweis' : warnings.length + ' Hinweise'} (siehe rechts). Trotzdem jetzt an ${name} senden?`
	}
	if (!window.confirm(question)) {
		return
	}
	sending.value = true
	try {
		const sent = await api.sendNow(post.value.id)
		const parts = ['Gesendet.']
		if (sent.detail) {
			parts.push(sent.detail + '.')
		}
		if (sent.note) {
			parts.push(sent.note)
		}
		showSuccess(parts.join(' '))
		if (form.verseCollectionId || form.poolCollectionId) {
			refreshText()
		}
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		sending.value = false
	}
}

async function duplicate() {
	try {
		const copy = await api.duplicate(post.value.id)
		upsertPost(copy)
		store.dirty = false
		go('edit', copy.id)
		showSuccess('Kopie angelegt. Sie ist pausiert, bis du sie aktivierst.')
	} catch (e) {
		showError(errorMessage(e))
	}
}

async function remove() {
	if (!window.confirm(`„${post.value.title}“ in den Papierkorb legen? Dort bleibt der Post 30 Tage und lässt sich wiederherstellen.`)) {
		return
	}
	try {
		await api.deletePost(post.value.id)
		removePost(post.value.id)
		store.dirty = false
		go('posts')
		showSuccess('In den Papierkorb gelegt')
	} catch (e) {
		showError(errorMessage(e))
	}
}

function restoreVersion(data, version) {
	const enabled = form.enabled
	Object.assign(form, formFrom(data))
	form.enabled = enabled
	showWarning(`Fassung vom ${fmtDateTimeShort(version.createdAt, timezone())} geladen. Zum Übernehmen bitte speichern.`)
}

// ---- Vorlage ---------------------------------------------------------------------------

const templateOpen = ref(false)
const templateName = ref('')
const templateSaving = ref(false)
const templateFields = computed(() => {
	const found = new Set()
	for (const text of [form.title, form.content]) {
		for (const m of (text || '').matchAll(/\[\[([^[\]]{1,40})\]\]/g)) {
			found.add(m[1].trim())
		}
	}
	return [...found]
})
const templateButtons = computed(() => [
	{ label: 'Abbrechen', callback: () => { templateOpen.value = false } },
	{ label: 'Vorlage speichern', type: 'submit', variant: 'primary', disabled: templateName.value.trim() === '' || templateSaving.value },
])
watch(templateOpen, (open) => {
	if (open && !templateName.value) {
		templateName.value = form.title.replace(/\[\[[^\]]*\]\]/g, '').trim()
	}
})

async function saveAsTemplate() {
	templateSaving.value = true
	try {
		const data = payload()
		delete data.enabled
		await api.createTemplate({ name: templateName.value.trim(), post: data })
		templateOpen.value = false
		showSuccess(`Vorlage „${templateName.value.trim()}“ gespeichert`)
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		templateSaving.value = false
	}
}

// ---- Datei --------------------------------------------------------------------------

async function pickFile() {
	const picker = getFilePickerBuilder('Datei für den Post wählen')
		.setMultiSelect(false)
		.allowDirectories(false)
		.addButton({
			label: 'Anhängen',
			variant: 'primary',
			callback: (nodes) => {
				const node = nodes[0]
				if (!node) {
					return
				}
				form.mediaPath = node.path
				form.mediaFileId = node.fileid ?? null
				thumbFailed.value = false
				mediaInfo.mime = node.mime || ''
				mediaInfo.size = node.size || 0
			},
		})
		.build()
	try {
		await picker.pick()
	} catch {
		// Auswahl abgebrochen
	}
}

function clearFile() {
	form.mediaPath = null
	form.mediaFileId = null
	form.mediaType = 'auto'
	mediaInfo.mime = ''
	mediaInfo.size = 0
}

// ---- Prüfung -------------------------------------------------------------------------------

const checking = ref(false)
const checkResult = ref(null)

async function runCheck(checkLinks = true) {
	checking.value = true
	try {
		checkResult.value = await api.checkDraft({ ...draftPayload(), checkLinks })
		return checkResult.value
	} catch (e) {
		showError(errorMessage(e))
		return null
	} finally {
		checking.value = false
	}
}

function issueIcon(level) {
	return level === 'error' ? IconAlert : (level === 'warning' ? IconAlertOutline : IconInfo)
}

// ---- Gleichzeitiges Bearbeiten -------------------------------------------------------------

const others = ref([])
const staleBy = ref('')
const othersText = computed(() => {
	const names = others.value.map(o => o.name)
	if (names.length === 1) {
		return `${names[0]} hat diesen Post gerade ebenfalls geöffnet.`
	}
	return `${names.slice(0, -1).join(', ')} und ${names[names.length - 1]} haben diesen Post gerade ebenfalls geöffnet.`
})
let presenceTimer = null

async function ping(active = true) {
	if (!post.value) {
		return
	}
	try {
		const result = await api.editing(post.value.id, active)
		if (!active) {
			return
		}
		others.value = result.others
		if (result.updatedAt > post.value.updatedAt && result.updatedBy !== currentUserId && !saving.value) {
			staleBy.value = result.updatedByName || 'Jemand'
		}
	} catch {
		// Anwesenheit ist nicht kritisch
	}
}

// ---- Vorschau --------------------------------------------------------------

let textRequest = 0
const refreshText = debounce(async () => {
	const id = ++textRequest
	try {
		const result = await api.previewDraft(draftPayload())
		if (id === textRequest) {
			Object.assign(textPreview, { buttons: [], poll: null, ...result })
		}
	} catch {
		// Vorschau ist nicht kritisch
	}
}, 300)

let scheduleRequest = 0
const refreshSchedule = debounce(async () => {
	const id = ++scheduleRequest
	try {
		const result = await api.previewSchedule(form.schedule, post.value?.runCount || 0, form.channelId)
		if (id === scheduleRequest) {
			schedulePreview.value = result
			scheduleError.value = ''
		}
	} catch (e) {
		if (id === scheduleRequest) {
			scheduleError.value = errorMessage(e)
		}
	}
}, 300)

watch(() => [form.content, form.parseMode, form.verseCollectionId, form.verseMode, form.poolCollectionId, form.poolMode, form.seriesId, JSON.stringify(form.options)], () => {
	checkResult.value = null
	refreshText()
})
// Hinweis auf die beste Sendezeit (aus den Reaktionen der letzten 180 Tage)
const bestTimes = reactive({})
const bestHint = computed(() => {
	const h = bestTimes[form.channelId]
	if (!h || !h.best || h.best.length === 0 || ['follow', 'sighting'].includes(form.schedule.type)) {
		return null
	}
	return { ...h, best: h.best.slice(0, 2) }
})
async function loadBestTime() {
	const id = form.channelId
	if (!id || bestTimes[id] !== undefined) {
		return
	}
	bestTimes[id] = null
	try {
		bestTimes[id] = await api.bestTime(id)
	} catch (e) {
		// Hinweis ist Zusatz
	}
}

watch(() => form.channelId, () => {
	loadBestTime()
	refreshSchedule()
	refreshText()
	if (form.seriesId && !channelSeries.value.some(s => s.id === form.seriesId)) {
		form.seriesId = null
	}
})
watch(() => form.schedule, () => {
	refreshSchedule()
	refreshText()
}, { deep: true })

onMounted(async () => {
	reloadCollections().catch(() => {})
	reloadSeries().catch(() => {})
	await load()
	loadBestTime()
	refreshText()
	refreshSchedule()
	if (post.value) {
		ping(true)
		presenceTimer = window.setInterval(() => ping(true), 30000)
	}
})

watch(() => post.value?.id, (id, old) => {
	if (id && !old && !presenceTimer) {
		ping(true)
		presenceTimer = window.setInterval(() => ping(true), 30000)
	}
})

onBeforeUnmount(() => {
	refreshText.cancel()
	refreshSchedule.cancel()
	refreshVerseImage.cancel()
	if (presenceTimer) {
		window.clearInterval(presenceTimer)
		ping(false)
	}
	store.dirty = false
})
</script>

<style scoped>
.editor__agent-actions {
	margin-top: 8px;
}
.editor__loading {
	display: flex;
	justify-content: center;
	padding: 48px;
}
.editor__form-root {
	display: flex;
	flex-direction: column;
	gap: 16px;
}
.editor__header {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px 12px;
	margin-left: 40px;
}
.editor__title {
	flex: 1 1 280px;
	min-width: 0;
	height: auto;
	margin: 0;
	padding: 4px 8px;
	border: 1px solid transparent;
	border-radius: var(--border-radius-element, 8px);
	background: transparent;
	font-size: 1.6em;
	font-weight: 600;
	line-height: 1.3;
}
.editor__title:hover {
	border-color: var(--color-border-dark);
}
.editor__title:focus {
	border-color: var(--color-primary-element);
	outline: none;
	box-shadow: 0 0 0 1px var(--color-primary-element);
}
.editor__actions {
	display: flex;
	align-items: center;
	gap: 8px;
}
.editor__byline {
	margin: -12px 0 0 92px;
}
.editor__review {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px;
	margin-top: 8px;
}
.editor__note {
	white-space: pre-wrap;
	font-weight: 600;
}
.editor__state--dirty {
	visibility: hidden;
}
.editor__approval {
	display: inline-flex;
	align-items: center;
	padding: 0 9px;
	min-height: 22px;
	border-radius: var(--border-radius-pill, 999px);
	font-size: 0.82em;
	font-weight: 600;
	white-space: nowrap;
}
.editor__approval--pending {
	background: color-mix(in srgb, var(--color-warning) 16%, transparent);
	color: var(--color-warning-text, var(--color-main-text));
}
.editor__approval--rejected {
	background: color-mix(in srgb, var(--color-error) 14%, transparent);
	color: var(--color-error-text, var(--color-error));
}
.editor__grid {
	display: grid;
	grid-template-columns: minmax(0, 1fr) minmax(280px, 380px);
	gap: 32px;
	align-items: start;
}
.editor__main {
	display: flex;
	flex-direction: column;
	gap: 28px;
	min-width: 0;
}
.editor__side {
	position: sticky;
	top: 12px;
}
.side {
	display: flex;
	flex-direction: column;
	gap: 16px;
}
.block {
	display: flex;
	flex-direction: column;
	gap: 14px;
}
.block__title {
	margin: 0;
	padding-bottom: 6px;
	border-bottom: 1px solid var(--color-border);
	font-size: 1.15em;
	font-weight: 600;
}
.block__hint {
	max-width: 70ch;
	margin: -4px 0 0;
	line-height: 1.5;
}
.block__link {
	color: var(--color-primary-element);
	text-decoration: underline;
}
.parts {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
	gap: 12px 24px;
}
.part {
	display: flex;
	flex-direction: column;
	gap: 8px;
	min-width: 0;
}
.part__mode {
	display: flex;
	align-items: center;
	flex-wrap: wrap;
	gap: 8px;
}
.part__mode select {
	flex: 1 1 auto;
	min-width: 0;
	margin: 0;
}
.block--switch {
	padding: 12px 0;
	border-top: 1px solid var(--color-border);
}
.editor__channel {
	min-width: 260px;
	max-width: 420px;
}
.media {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px 12px;
}
.media__file {
	display: flex;
	align-items: center;
	gap: 10px;
	min-width: 0;
	flex: 1 1 100%;
}
.media__thumb {
	width: 48px;
	height: 48px;
	border-radius: var(--border-radius-element, 8px);
	object-fit: cover;
}
.media__icon {
	display: inline-flex;
	align-items: center;
	justify-content: center;
	width: 48px;
	height: 48px;
	border-radius: var(--border-radius-element, 8px);
	background: var(--color-background-dark);
}
.media__name {
	display: flex;
	flex-direction: column;
	min-width: 0;
}
.media__name > * {
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}
.media__type {
	display: inline-flex;
	align-items: center;
	gap: 8px;
}
.media__type select {
	margin: 0;
}
.options {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(260px, 1fr));
	gap: 0 16px;
}
.dates__summary {
	margin: 0 0 8px;
	font-weight: 600;
	line-height: 1.4;
}
.dates__list {
	margin: 0;
	padding: 0;
	list-style: none;
}
.dates__list li {
	display: flex;
	justify-content: space-between;
	gap: 8px;
	padding: 5px 0;
	border-bottom: 1px solid var(--color-border);
}
.dates__first {
	font-weight: 600;
}
.dates__error {
	display: flex;
	align-items: flex-start;
	gap: 6px;
	margin: 0;
	color: var(--color-error-text, var(--color-error));
}
.dates__note {
	margin: 10px 0 0;
	font-size: 0.88em;
}
.block__row {
	display: flex;
	flex-wrap: wrap;
	align-items: flex-end;
	gap: 12px 20px;
}
.kind {
	display: inline-flex;
	padding: 3px;
	border-radius: var(--border-radius-pill, 999px);
	background: var(--color-background-dark);
}
.kind__item {
	display: inline-flex;
	align-items: center;
	gap: 6px;
	min-height: 36px;
	margin: 0;
	padding: 0 14px;
	border: none;
	border-radius: var(--border-radius-pill, 999px);
	background: transparent;
	color: var(--color-main-text);
	font-weight: normal;
}
.kind__item--on {
	background: var(--color-main-background);
	box-shadow: 0 1px 2px rgba(0, 0, 0, 0.15);
	font-weight: 600;
}
.kind__item:focus-visible {
	outline: 2px solid var(--color-primary-element);
	outline-offset: 1px;
}
.field {
	display: flex;
	flex-direction: column;
	gap: 4px;
	min-width: 0;
}
.field > span {
	font-size: 0.9em;
	color: var(--color-text-maxcontrast);
}
.field select,
.field input[type='range'] {
	margin: 0;
	width: 100%;
}
.field--inline {
	flex-direction: row;
	align-items: center;
	gap: 8px;
}
.field--inline > span {
	font-size: 1em;
	color: inherit;
}
.field input[type='color'] {
	width: 44px;
	height: 34px;
	margin: 0;
	padding: 2px;
}
.verse-image {
	display: flex;
	flex-direction: column;
	gap: 10px;
	padding: 12px 14px;
	border-radius: var(--border-radius-large, 12px);
	background: var(--color-background-hover);
}
.verse-image__grid {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
	gap: 12px 20px;
	align-items: end;
}
.verse-image__folder {
	grid-column: 1 / -1;
}
.verse-image__actions {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px 12px;
}
.live {
	display: flex;
	flex-direction: column;
	gap: 10px;
	max-width: 560px;
}
.stages {
	display: flex;
	flex-direction: column;
	gap: 6px;
	margin: 10px 0 4px;
	padding: 0;
	list-style: none;
}
.stages__item {
	display: flex;
	align-items: flex-start;
	gap: 10px;
}
.stages__mark {
	display: inline-flex;
	flex: 0 0 auto;
	align-items: center;
	justify-content: center;
	width: 22px;
	height: 22px;
	border: 2px solid var(--color-border-dark);
	border-radius: 50%;
	font-size: 0.8em;
	font-weight: 600;
}
.stages__item--done .stages__mark {
	border-color: var(--color-success);
	background: var(--color-success);
	color: #fff;
}
.stages__item--now .stages__mark {
	border-color: var(--color-warning);
	background: var(--color-warning);
	color: var(--color-warning-text, #000);
}
.check {
	display: flex;
	flex-direction: column;
	gap: 8px;
}
.check__ok {
	display: flex;
	align-items: center;
	gap: 6px;
	margin: 0;
	color: var(--color-success-text, var(--color-success));
}
.check__list {
	display: flex;
	flex-direction: column;
	gap: 6px;
	margin: 0;
	padding: 0;
	list-style: none;
}
.check__item {
	display: flex;
	align-items: flex-start;
	gap: 6px;
	line-height: 1.4;
}
.check__icon {
	flex: 0 0 auto;
	margin-top: 1px;
}
.check__item--error .check__icon {
	color: var(--color-error-text, var(--color-error));
}
.check__item--warning .check__icon {
	color: var(--color-warning-text, var(--color-warning));
}
.check__item--info .check__icon {
	color: var(--color-text-maxcontrast);
}
.check__note {
	margin: 0;
	font-size: 0.85em;
}
.conflict__text {
	margin: 0 0 8px;
	font-weight: 600;
}
.tpl {
	display: flex;
	flex-direction: column;
	gap: 10px;
	padding-bottom: 8px;
}
.tpl p {
	margin: 0;
	line-height: 1.5;
}
.tpl code {
	padding: 0 4px;
	border-radius: 4px;
	background: var(--color-background-dark);
}
.tpl__field {
	display: inline-block;
	margin: 2px 4px 2px 0;
	padding: 0 8px;
	border-radius: var(--border-radius-pill, 999px);
	background: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
}
@media (max-width: 1024px) {
	.editor__grid {
		grid-template-columns: minmax(0, 1fr);
	}
	.editor__side {
		position: static;
	}
}
@media (max-width: 700px) {
	.editor__header {
		margin-left: 36px;
	}
	.editor__byline {
		margin-left: 0;
	}
	.editor__actions {
		flex: 1 1 100%;
		justify-content: flex-end;
	}
}
.besthint {
	display: flex;
	align-items: flex-start;
	gap: 8px;
	margin: 12px 0 0;
	padding: 8px 12px;
	border-radius: var(--border-radius-element, 8px);
	background: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
	font-size: 0.92em;
	line-height: 1.45;
}
.besthint :deep(svg) {
	flex: none;
	margin-top: 1px;
}
</style>
