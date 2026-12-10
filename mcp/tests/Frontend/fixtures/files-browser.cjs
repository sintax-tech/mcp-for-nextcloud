/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
'use strict'

// Fictional tool replies for frontend tests and documentation captures.
const directory = '/Contratos'
const textPath = directory + '/Proposta & revisão #02.docx'
const imagePath = directory + '/Fachada.png'

const row = (id, path, mime, size, mtime) => ({
	id, path, name: path.split('/').at(-1), mime, size, mtime, isDir: mime === 'httpd/unix-directory',
})

function folder(path, entries, more = { offset: 0, limit: 25, nextOffset: null }) {
	return { structuredContent: { filesBrowser: { kind: 'folder', path, entries, hasMore: more.nextOffset !== null, ...more } } }
}

const root = folder('/', [
	row('101', directory, 'httpd/unix-directory', 0, 'Thu, 10 Dec 2026 14:10:00 GMT'),
	row('102', '/Proposta.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 86016, 'Wed, 09 Dec 2026 13:30:00 GMT'),
	row('103', '/Orçamento.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 31744, 'Sat, 05 Dec 2026 14:40:00 GMT'),
])
const textFile = row('9007199254740993', textPath, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 86016, 'Wed, 09 Dec 2026 13:30:00 GMT')
const imageFile = row('105', imagePath, 'image/png', 23552, 'Mon, 07 Dec 2026 15:25:00 GMT')
const contractFiles = folder(directory, [imageFile, textFile])
const textPreview = {
	content: [{ type: 'text', text: 'Proposta de serviços\n\nEscopo\nRevisar os materiais de apresentação e entregar os arquivos finais em dois formatos.\n\nPrazo\nDez dias úteis após a aprovação da proposta.' }],
}
const imagePreview = {
	content: [{
		type: 'image', mimeType: 'image/png',
		data: 'iVBORw0KGgoAAAANSUhEUgAAAHgAAABMCAIAAAAp7eQ+AAABiElEQVR42u3ZMW7CMBSAYZ8LqRMjC+IATOUQSGXp1gkh'
			+ 'tedAHAGxsTJU6tTOlXoAWBgiRW4SEtsxzy/4l/41EXxKHOfFHL5/SSADAdBAE9BAA40C0EAT0EADjQLQQBddvtZFON4L'
			+ 'uiS2QzMydKMy1pGhW5SxBnpo0J3KWAMNNNDa1uiPybg9oO9OrJ97APtoL2W11qrfDAOI1XLrnXX0VNZmrXF6F4VYG7d5'
			+ 'eGUl1iYHZQ3WRhXx+e8kVo7Q5UUHtF+rp5Fjlbsb6PjEdWVhaOFVOw30reeVMLTkQxJoIeuUS4ddcThrdDj0cffuXqkw'
			+ 'XW7qeTk2nsE+yaNt74AG2vUvTF/ndkBHhq741gM6AnSnsq810OHKXtZA91J2twYaaKAFoFO9GQYoO1oDDfT/3p5nLQEN'
			+ 'NNBAJ4Rm1wE00EAHf2HJaNaRFjqj6V1y6Fzm0Rqgs/jCogp6tZjZAQ000EADDTTQQKuG3mxfhtLP594rVT8eaKCBBhpo'
			+ 'oIEGGmiggQYaaKCBFukKFljWQd9eyvMAAAAASUVORK5CYII=',
	}],
}

module.exports = { directory, textPath, imagePath, root, contractFiles, textFile, imageFile, textPreview, imagePreview, row, folder }
