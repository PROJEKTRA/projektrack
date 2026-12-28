{{--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only

    Hidden fields of every form: which step it belongs to, and that it comes from this page.
--}}
<input type="hidden" name="step" value="{{ $step }}">
<input type="hidden" name="form" value="{{ $form ?? '' }}">
