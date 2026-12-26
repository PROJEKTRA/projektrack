# Vom ersten Kunden zur ersten Rechnung

Sie legen einen Kunden an, arbeiten eine Stunde für ihn und schicken die Rechnung. Das dauert etwa eine Viertelstunde. Sie probieren mit erfundenen Namen? Dann hören Sie nach der Vorschau in Schritt 8 auf und verwerfen den Entwurf: Eine ausgestellte Rechnung hat eine echte Nummer und bleibt.

Sie brauchen die Rechte der Administration, jemanden, der Ihre Zeit freigibt, und die Daten Ihrer Firma in den Einstellungen der Rechnungen.

## 1. Legen Sie den Kunden an

1. Öffnen Sie **{crm:title}** und wählen Sie **{crm:new}**.
2. Tragen Sie **{crm:field.name}** und unter **{crm:section.billing}** die Adresse ein.
3. Wählen Sie unter **{crm:section.tax}** den **{crm:field.tax_status}**. Der Satz darunter sagt, wie eine Rechnung besteuert würde. Eine Firma in Bosnien und Herzegowina braucht auch ihre PDV-Nummer oder Steuernummer (JIB).
4. Wählen Sie **{crm:save}**.

## 2. Legen Sie das Projekt an

1. Öffnen Sie **{projects:title}** und wählen Sie **{projects:new}**.
2. Tragen Sie unter **{projects:field.name}** einen Namen ein und wählen Sie unter **{projects:field.company}** Ihren Kunden.
3. Wählen Sie **{projects:save}**. Die Seite des Projekts öffnet sich, und Sie leiten es.

## 3. Sagen Sie, was zu tun ist

1. Wählen Sie auf der Seite des Projekts **{projects:new_package}**.
2. Tragen Sie unter **{projects:field.name}** zum Beispiel "Beratung" ein und wählen Sie **{projects:save}**.

Zeit wird auf Arbeitspakete gebucht, darum braucht jedes Projekt mindestens eines.

## 4. Legen Sie den Preis einer Stunde fest

1. Öffnen Sie **{rates:title}** und wählen Sie **{rates:new}**.
2. Nehmen Sie als **{rates:field.kind}** **{rates:kind.sales}** und wählen Sie unter **{rates:field.scope}** **{rates:scope.company}** und Ihren Kunden.
3. Tragen Sie **{rates:field.rate}** und den ersten Tag ein und wählen Sie **{rates:save}**.

## 5. Buchen Sie eine Stunde

1. Öffnen Sie **{timesheets:title}**. Eine Zeile ist ein Arbeitspaket, eine Spalte ein Tag.
2. Klicken Sie in der Zeile Ihres Projekts auf das Feld von heute und tippen Sie `1`. Gespeichert wird, wenn Sie das Feld verlassen.
3. Schreiben Sie unter der Tabelle in **{timesheets:note}**, was Sie gemacht haben.

## 6. Reichen Sie ein und geben Sie frei

1. Wählen Sie **{timesheets:submit}**.
2. Niemand gibt die eigene Zeit frei. Bitten Sie jemanden mit dem Recht dazu, **{timesheets:approvals.title}** zu öffnen, den Eintrag anzuhaken und **{timesheets:approvals.approve}** zu wählen.

Nur freigegebene Zeit kommt auf eine Rechnung. Sie arbeiten allein? Dann schreiben Sie die Stunde als Position einer freien Rechnung: **{invoices:new_kind.free}** im nächsten Schritt.

## 7. Machen Sie die Rechnung aus der Zeit

1. Öffnen Sie **{invoices:title}**, wählen Sie **{invoices:new}** und dann **{invoices:new_kind.time}**.
2. Wählen Sie das Projekt und den Zeitraum, dann **{invoices:create}**.
3. Der Entwurf zeigt die Stunde, den Preis, die Steuer und den Grund für die Steuer.

## 8. Prüfen Sie und stellen Sie aus

1. Wählen Sie **{invoices:draft.preview}** und lesen Sie die Rechnung so, wie Ihr Kunde sie sieht.
2. In Bosnien und Herzegowina wählen Sie **{invoices:fiscal}** und tragen die Nummer des Belegs ein.
3. Wählen Sie **{invoices:finalize}**. Sie bestätigen mit dem Code aus Ihrer App. Die Rechnung bekommt ihre Nummer und ändert sich nicht mehr.

## 9. Schicken Sie sie und erfassen Sie die Zahlung

1. Wählen Sie **{invoices:send.title}** oder übergeben Sie das PDF selbst.
2. Ist das Geld da, wählen Sie **{invoices:pay}** und tragen den Betrag ein. Die Rechnung ist bezahlt.
